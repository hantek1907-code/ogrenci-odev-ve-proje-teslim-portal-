<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

$page = (string) ($_GET['page'] ?? 'dashboard');
$allowedPages = ['login', 'dashboard', 'courses', 'assignments', 'submissions', 'users'];
if (!in_array($page, $allowedPages, true)) {
    http_response_code(404);
    render_error(404, 'Aradığınız sayfa bulunamadı.');
    exit;
}

try {
    $pdo = db();
} catch (RuntimeException $exception) {
    http_response_code(503);
    echo '<!doctype html><html lang="tr"><meta charset="utf-8"><link rel="stylesheet" href="assets/style.css"><main class="error-page"><div class="error-card"><span class="eyebrow">KURULUM GEREKLİ</span><h1>Portal hazır değil</h1><p>Önce proje kök dizininde <code>php scripts/init.php --demo</code> komutunu çalıştırarak veritabanını hazırlayın.</p></div></main></html>';
    exit;
}

$installed = $pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'users'")->fetchColumn();
if (!$installed) {
    http_response_code(503);
    echo '<!doctype html><html lang="tr"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="assets/style.css"><main class="error-page"><div class="error-card"><span class="eyebrow">KURULUM GEREKLİ</span><h1>Veritabanı kurulmadı</h1><p>Proje kök dizininde <code>php scripts/init.php --demo</code> komutunu çalıştırın; ardından bu sayfayı yenileyin.</p></div></main></html>';
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'login') {
        $email = trim((string) ($_POST['email'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        $statement = $pdo->prepare('SELECT id, full_name, email, password_hash, role FROM users WHERE email = ?');
        $statement->execute([$email]);
        $user = $statement->fetch();
        if (!$user || !password_verify($password, $user['password_hash'])) {
            flash('E-posta veya şifre hatalı.', 'error');
            redirect('login');
        }
        session_regenerate_id(true);
        unset($user['password_hash']);
        $_SESSION['user'] = $user;
        redirect('dashboard');
    }

    $user = require_login();

    if ($action === 'logout') {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], '', $params['secure'], $params['httponly']);
        }
        session_destroy();
        redirect('login');
    }

    if ($action === 'course_save') {
        require_role(['admin']);
        $id = (int) ($_POST['id'] ?? 0);
        $name = trim((string) ($_POST['name'] ?? ''));
        $code = strtoupper(trim((string) ($_POST['code'] ?? '')));
        $description = trim((string) ($_POST['description'] ?? ''));
        $instructorId = (int) ($_POST['instructor_id'] ?? 0);
        if (mb_strlen($name) < 3 || mb_strlen($name) > 120 || !preg_match('/^[A-Z0-9._-]{2,20}$/', $code)) {
            fail('Ders adı 3–120 karakter, ders kodu 2–20 karakter olmalı; kod yalnızca harf, rakam, nokta, tire ve alt çizgi içerebilir.');
        }
        if (mb_strlen($description) > 2000) {
            fail('Ders açıklaması en fazla 2000 karakter olabilir.');
        }
        if ($instructorId > 0) {
            $check = $pdo->prepare("SELECT COUNT(*) FROM users WHERE id = ? AND role = 'academic'");
            $check->execute([$instructorId]);
            if (!(int) $check->fetchColumn()) {
                fail('Seçilen akademisyen hesabı geçerli değil.');
            }
        }
        try {
            if ($id > 0) {
                $statement = $pdo->prepare('UPDATE courses SET name = ?, code = ?, description = ?, instructor_id = ? WHERE id = ?');
                $statement->execute([$name, $code, $description, $instructorId ?: null, $id]);
            } else {
                $statement = $pdo->prepare('INSERT INTO courses (name, code, description, instructor_id) VALUES (?, ?, ?, ?)');
                $statement->execute([$name, $code, $description, $instructorId ?: null]);
            }
        } catch (PDOException $exception) {
            if (str_contains($exception->getMessage(), 'UNIQUE')) {
                fail('Bu ders kodu zaten kullanılıyor.');
            }
            throw $exception;
        }
        flash($id ? 'Ders bilgileri güncellendi.' : 'Yeni ders oluşturuldu.');
        redirect('courses');
    }

    if ($action === 'course_delete') {
        require_role(['admin']);
        $filesQuery = $pdo->prepare(
            'SELECT s.stored_name FROM submissions s JOIN assignments a ON a.id = s.assignment_id WHERE a.course_id = ?'
        );
        $filesQuery->execute([(int) ($_POST['id'] ?? 0)]);
        $storedNames = $filesQuery->fetchAll(PDO::FETCH_COLUMN);
        $statement = $pdo->prepare('DELETE FROM courses WHERE id = ?');
        $statement->execute([(int) ($_POST['id'] ?? 0)]);
        foreach ($storedNames as $storedName) {
            remove_uploaded_file($storedName);
        }
        flash('Ders ve bu derse bağlı ödev/kayıtlar silindi.');
        redirect('courses');
    }

    if ($action === 'assignment_save') {
        require_role(['admin', 'academic']);
        $id = (int) ($_POST['id'] ?? 0);
        $courseId = (int) ($_POST['course_id'] ?? 0);
        $title = trim((string) ($_POST['title'] ?? ''));
        $description = trim((string) ($_POST['description'] ?? ''));
        $dueInput = trim((string) ($_POST['due_at'] ?? ''));
        $maxScore = filter_var($_POST['max_score'] ?? null, FILTER_VALIDATE_INT);
        $due = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $dueInput, new DateTimeZone(date_default_timezone_get()));
        if (mb_strlen($title) < 3 || mb_strlen($title) > 160 || !$due || $due->format('Y-m-d\TH:i') !== $dueInput) {
            fail('Ödev başlığı veya son teslim tarihi geçerli değil.');
        }
        if (mb_strlen($description) > 5000 || $maxScore === false || $maxScore < 1 || $maxScore > 1000) {
            fail('Açıklama en fazla 5000 karakter, tam puan ise 1–1000 arasında olmalıdır.');
        }
        $courseCheck = $pdo->prepare('SELECT id FROM courses WHERE id = ?');
        $courseCheck->execute([$courseId]);
        if (!$courseCheck->fetchColumn()) {
            fail('Geçerli bir ders seçin.');
        }
        if ($id > 0) {
            $statement = $pdo->prepare('UPDATE assignments SET course_id = ?, title = ?, description = ?, due_at = ?, max_score = ? WHERE id = ?');
            $statement->execute([$courseId, $title, $description, $due->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'), $maxScore, $id]);
        } else {
            $statement = $pdo->prepare('INSERT INTO assignments (course_id, title, description, due_at, max_score, created_by) VALUES (?, ?, ?, ?, ?, ?)');
            $statement->execute([$courseId, $title, $description, $due->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'), $maxScore, $user['id']]);
        }
        flash($id ? 'Ödev güncellendi.' : 'Ödev oluşturuldu.');
        redirect('assignments');
    }

    if ($action === 'assignment_delete') {
        require_role(['admin', 'academic']);
        $id = (int) ($_POST['id'] ?? 0);
        $filesQuery = $pdo->prepare('SELECT stored_name FROM submissions WHERE assignment_id = ?');
        $filesQuery->execute([$id]);
        $storedNames = $filesQuery->fetchAll(PDO::FETCH_COLUMN);
        $pdo->prepare('DELETE FROM assignments WHERE id = ?')->execute([$id]);
        foreach ($storedNames as $storedName) {
            remove_uploaded_file($storedName);
        }
        flash('Ödev ve bağlı teslimler silindi.');
        redirect('assignments');
    }

    if ($action === 'user_save') {
        require_role(['admin']);
        $id = (int) ($_POST['id'] ?? 0);
        $name = trim((string) ($_POST['full_name'] ?? ''));
        $email = trim((string) ($_POST['email'] ?? ''));
        $role = (string) ($_POST['role'] ?? '');
        $password = (string) ($_POST['password'] ?? '');
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120 || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || mb_strlen($email) > 190 || !in_array($role, ['admin', 'academic', 'student'], true)) {
            fail('Ad, e-posta veya rol alanı geçerli değil.');
        }
        if (!$id && strlen($password) < 10) {
            fail('Yeni hesap şifresi en az 10 karakter olmalıdır.');
        }
        if ($password !== '' && strlen($password) < 10) {
            fail('Yeni şifre en az 10 karakter olmalıdır.');
        }
        if ($id === (int) $user['id'] && $role !== 'admin') {
            fail('Kendi yönetici hesabınızın rolünü değiştiremezsiniz.');
        }
        if ($id > 0 && $role !== 'academic') {
            $instructorCheck = $pdo->prepare('SELECT COUNT(*) FROM courses WHERE instructor_id = ?');
            $instructorCheck->execute([$id]);
            if ((int) $instructorCheck->fetchColumn() > 0) {
                fail('Bu akademisyene ders atanmış. Önce dersin akademisyen atamasını değiştirin.');
            }
        }
        try {
            if ($id) {
                if ($password !== '') {
                    $statement = $pdo->prepare('UPDATE users SET full_name = ?, email = ?, role = ?, password_hash = ? WHERE id = ?');
                    $statement->execute([$name, $email, $role, password_hash($password, PASSWORD_DEFAULT), $id]);
                } else {
                    $statement = $pdo->prepare('UPDATE users SET full_name = ?, email = ?, role = ? WHERE id = ?');
                    $statement->execute([$name, $email, $role, $id]);
                }
                if ((int) $user['id'] === $id) {
                    $_SESSION['user']['full_name'] = $name;
                    $_SESSION['user']['email'] = $email;
                    $_SESSION['user']['role'] = $role;
                }
            } else {
                $statement = $pdo->prepare('INSERT INTO users (full_name, email, role, password_hash) VALUES (?, ?, ?, ?)');
                $statement->execute([$name, $email, $role, password_hash($password, PASSWORD_DEFAULT)]);
            }
        } catch (PDOException $exception) {
            if (str_contains($exception->getMessage(), 'UNIQUE')) {
                fail('Bu e-posta adresiyle kayıtlı bir hesap zaten var.');
            }
            throw $exception;
        }
        flash($id ? 'Kullanıcı bilgileri güncellendi.' : 'Kullanıcı hesabı oluşturuldu.');
        redirect('users');
    }

    if ($action === 'user_delete') {
        require_role(['admin']);
        $id = (int) ($_POST['id'] ?? 0);
        if ($id === (int) $user['id']) {
            fail('Oturum açtığınız yönetici hesabını silemezsiniz.');
        }
        $filesQuery = $pdo->prepare('SELECT stored_name FROM submissions WHERE student_id = ?');
        $filesQuery->execute([$id]);
        $storedNames = $filesQuery->fetchAll(PDO::FETCH_COLUMN);
        $statement = $pdo->prepare('DELETE FROM users WHERE id = ?');
        $statement->execute([$id]);
        foreach ($storedNames as $storedName) {
            remove_uploaded_file($storedName);
        }
        flash('Kullanıcı hesabı silindi.');
        redirect('users');
    }

    if ($action === 'enroll') {
        require_role(['student']);
        $courseId = (int) ($_POST['course_id'] ?? 0);
        $statement = $pdo->prepare('INSERT OR IGNORE INTO enrollments (student_id, course_id) SELECT ?, id FROM courses WHERE id = ?');
        $statement->execute([$user['id'], $courseId]);
        if ($statement->rowCount()) {
            flash('Derse kaydınız oluşturuldu.');
        } else {
            flash('Ders bulunamadı veya bu derse zaten kayıtlısınız.', 'info');
        }
        redirect('courses');
    }

    if ($action === 'submission_save') {
        require_role(['student']);
        $assignmentId = (int) ($_POST['assignment_id'] ?? 0);
        $statement = $pdo->prepare(
            'SELECT a.id, a.due_at FROM assignments a
             JOIN enrollments e ON e.course_id = a.course_id AND e.student_id = ?
             WHERE a.id = ?'
        );
        $statement->execute([$user['id'], $assignmentId]);
        $assignment = $statement->fetch();
        if (!$assignment) {
            fail('Ödev bulunamadı veya ilgili derse kayıtlı değilsiniz.');
        }
        if (new DateTimeImmutable($assignment['due_at'], new DateTimeZone('UTC')) < new DateTimeImmutable('now', new DateTimeZone('UTC'))) {
            fail('Son teslim tarihi geçtiği için dosya yüklenemedi.');
        }
        $existingQuery = $pdo->prepare('SELECT * FROM submissions WHERE assignment_id = ? AND student_id = ?');
        $existingQuery->execute([$assignmentId, $user['id']]);
        $existing = $existingQuery->fetch();
        $file = $_FILES['submission_file'] ?? null;
        if (!$file || $file['error'] === UPLOAD_ERR_NO_FILE) {
            fail($existing ? 'Teslimi güncellemek için yeni bir PDF veya ZIP dosyası seçin.' : 'İlk teslim için bir PDF veya ZIP dosyası seçin.');
        }
        if ($file && $file['error'] !== UPLOAD_ERR_NO_FILE) {
            if ($file['error'] !== UPLOAD_ERR_OK || $file['size'] < 1 || $file['size'] > 20 * 1024 * 1024) {
                fail('Dosya yüklenemedi. Dosya boyutu 20 MB veya altında olmalıdır.');
            }
            $originalName = basename(str_replace('\\', '/', (string) $file['name']));
            $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
            $allowed = [
                'pdf' => ['application/pdf'],
                'zip' => ['application/zip', 'application/x-zip', 'application/x-zip-compressed', 'application/octet-stream'],
            ];
            if (!isset($allowed[$extension]) || !in_array($mime, $allowed[$extension], true)) {
                fail('Yalnızca içeriği doğrulanmış PDF veya ZIP dosyaları kabul edilir.');
            }
            $uploadDirectory = dirname(__DIR__) . '/storage/uploads';
            if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0775, true) && !is_dir($uploadDirectory)) {
                throw new RuntimeException('Yükleme klasörü oluşturulamadı.');
            }
            $storedName = bin2hex(random_bytes(24)) . '.' . $extension;
            if (!move_uploaded_file($file['tmp_name'], $uploadDirectory . '/' . $storedName)) {
                fail('Dosya sunucuya taşınamadı.');
            }
            $originalName = preg_replace('/[\x00-\x1F\x7F]/u', '', $originalName) ?: 'teslim.' . $extension;
            $originalName = mb_substr($originalName, 0, 180);
            try {
                if ($existing) {
                    $save = $pdo->prepare(
                        'UPDATE submissions SET stored_name = ?, original_name = ?, mime_type = ?, file_size = ?, submitted_at = CURRENT_TIMESTAMP,
                         score = NULL, feedback = \'\', graded_by = NULL, graded_at = NULL WHERE id = ?'
                    );
                    $save->execute([$storedName, $originalName, $mime, (int) $file['size'], $existing['id']]);
                    $oldPath = $uploadDirectory . '/' . basename($existing['stored_name']);
                    if (is_file($oldPath)) {
                        unlink($oldPath);
                    }
                } else {
                    $save = $pdo->prepare(
                        'INSERT INTO submissions (assignment_id, student_id, stored_name, original_name, mime_type, file_size)
                         VALUES (?, ?, ?, ?, ?, ?)'
                    );
                    $save->execute([$assignmentId, $user['id'], $storedName, $originalName, $mime, (int) $file['size']]);
                }
            } catch (PDOException $exception) {
                $newPath = $uploadDirectory . '/' . $storedName;
                if (is_file($newPath)) {
                    unlink($newPath);
                }
                throw $exception;
            }
        }
        flash('Ödev dosyanız başarıyla teslim edildi.');
        redirect('submissions');
    }

    if ($action === 'submission_grade') {
        require_role(['admin', 'academic']);
        $submissionId = (int) ($_POST['id'] ?? 0);
        $score = filter_var($_POST['score'] ?? null, FILTER_VALIDATE_FLOAT);
        $feedback = trim((string) ($_POST['feedback'] ?? ''));
        $check = $pdo->prepare(
            'SELECT s.id, a.max_score FROM submissions s JOIN assignments a ON a.id = s.assignment_id WHERE s.id = ?'
        );
        $check->execute([$submissionId]);
        $submission = $check->fetch();
        if (!$submission || $score === false || $score < 0 || $score > (float) $submission['max_score'] || mb_strlen($feedback) > 3000) {
            fail('Teslim, puan veya geri bildirim geçerli değil. Puan ödevin tam puanını aşamaz.');
        }
        $statement = $pdo->prepare(
            'UPDATE submissions SET score = ?, feedback = ?, graded_by = ?, graded_at = CURRENT_TIMESTAMP WHERE id = ?'
        );
        $statement->execute([$score, $feedback, $user['id'], $submissionId]);
        flash('Not ve geri bildirim kaydedildi.');
        redirect('submissions');
    }

    if ($action === 'submission_delete') {
        $submissionId = (int) ($_POST['id'] ?? 0);
        $query = $pdo->prepare('SELECT * FROM submissions WHERE id = ?');
        $query->execute([$submissionId]);
        $submission = $query->fetch();
        if (!$submission || ((int) $submission['student_id'] !== (int) $user['id'] && $user['role'] !== 'admin')) {
            fail('Bu teslimi silme yetkiniz bulunmuyor.');
        }
        if ($user['role'] === 'student') {
            $dueQuery = $pdo->prepare('SELECT due_at FROM assignments WHERE id = ?');
            $dueQuery->execute([$submission['assignment_id']]);
            $dueAt = $dueQuery->fetchColumn();
            if (!$dueAt || new DateTimeImmutable($dueAt, new DateTimeZone('UTC')) < new DateTimeImmutable('now', new DateTimeZone('UTC'))) {
                fail('Son teslim tarihi geçen dosya silinemez.');
            }
        }
        $pdo->prepare('DELETE FROM submissions WHERE id = ?')->execute([$submissionId]);
        remove_uploaded_file($submission['stored_name']);
        flash('Teslim kaydı silindi.');
        redirect('submissions');
    }

    fail('İstenen işlem tanınmıyor.');
}

if ($page === 'login' && current_user()) {
    redirect('dashboard');
}
if ($page !== 'login') {
    $user = require_login();
}

if (isset($_GET['download'])) {
    $user = require_login();
    $statement = $pdo->prepare(
        'SELECT s.*, a.title AS assignment_title FROM submissions s
         JOIN assignments a ON a.id = s.assignment_id WHERE s.id = ?'
    );
    $statement->execute([(int) $_GET['download']]);
    $submission = $statement->fetch();
    if (!$submission || !can_access_submission($user, $submission)) {
        http_response_code(404);
        render_error(404, 'Dosya bulunamadı.');
        exit;
    }
    $path = dirname(__DIR__) . '/storage/uploads/' . basename($submission['stored_name']);
    if (!is_file($path)) {
        http_response_code(404);
        render_error(404, 'Teslim dosyası artık sunucuda bulunmuyor.');
        exit;
    }
    header('Content-Type: ' . $submission['mime_type']);
    header('Content-Length: ' . filesize($path));
    header('Content-Disposition: attachment; filename="' . addcslashes($submission['original_name'], '"\\') . '"; filename*=UTF-8\'\'' . rawurlencode($submission['original_name']));
    header('Cache-Control: private, no-store');
    readfile($path);
    exit;
}

$titles = [
    'dashboard' => 'Genel Bakış',
    'courses' => 'Dersler',
    'assignments' => 'Ödevler',
    'submissions' => 'Teslimler',
    'users' => 'Kullanıcılar',
];
$title = $titles[$page] ?? 'Giriş';
$flashMessage = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

if ($page === 'login') {
    ?><!doctype html>
    <html lang="tr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Giriş — Ödev Portalı</title><link rel="stylesheet" href="assets/style.css"></head>
    <body><main class="login-page"><section class="login-card">
        <div class="brand"><span class="brand-mark">ÖP</span><span>Ödev Portalı<small>Ergani MYO · Akademik çalışma alanı</small></span></div>
        <span class="eyebrow">GÜVENLİ PORTAL GİRİŞİ</span><h1>Tekrar hoş geldiniz</h1><p>Derslerinizi ve proje teslimlerinizi yönetmek için giriş yapın.</p>
        <?php if ($flashMessage): ?><div class="notice <?= e($flashMessage['type']) ?>"><?= e($flashMessage['message']) ?></div><?php endif; ?>
        <form method="post" action="index.php?page=login">
            <?= csrf_field() ?><input type="hidden" name="action" value="login">
            <div class="field"><label for="email">E-posta adresi</label><input id="email" name="email" type="email" autocomplete="username" required maxlength="190"></div>
            <div class="field"><label for="password">Şifre</label><input id="password" name="password" type="password" autocomplete="current-password" required></div>
            <button type="submit">Giriş yap <span aria-hidden="true">→</span></button>
        </form>
        <div class="demo-box"><strong>İlk kurulum demo hesapları</strong><br>Yönetici: admin@example.test / Admin123!<br>Akademisyen: akademisyen@example.test / Akademisyen123!<br>Öğrenci: ogrenci@example.test / Ogrenci123!</div>
        <div class="login-footer">Bu proje Dicle Üniversitesi Ergani MYO 2026-2027 Güz Dönemi İnternet Programcılığı 2 dersi kapsamında gerçekleştirilmiştir.<br><br>Güvenli oturum, rol tabanlı erişim ve korumalı dosya yükleme.</div>
    </section></main></body></html><?php
    exit;
}

$nav = [
    'dashboard' => ['⌂', 'Genel Bakış', ['admin', 'academic', 'student']],
    'courses' => ['▤', 'Dersler', ['admin', 'academic', 'student']],
    'assignments' => ['▧', 'Ödevler', ['admin', 'academic', 'student']],
    'submissions' => ['⇧', 'Teslimler', ['admin', 'academic', 'student']],
    'users' => ['♙', 'Kullanıcılar', ['admin']],
];
$roleNames = ['admin' => 'Yönetici', 'academic' => 'Akademisyen', 'student' => 'Öğrenci'];
$initial = mb_strtoupper(mb_substr($user['full_name'], 0, 1));
?>
<!doctype html>
<html lang="tr">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title><?= e($title) ?> — Ödev Portalı</title><link rel="stylesheet" href="assets/style.css"></head>
<body>
<div class="app-shell">
    <aside class="sidebar" id="sidebar">
        <a class="brand" href="index.php"><span class="brand-mark">ÖP</span><span>Ödev Portalı<small>Ergani MYO · 2026–2027</small></span></a>
        <div class="nav-caption">ÇALIŞMA ALANI</div>
        <?php foreach ($nav as $key => [$icon, $label, $roles]): ?>
            <?php if (in_array($user['role'], $roles, true)): ?>
                <a class="nav-link <?= $page === $key ? 'active' : '' ?>" href="index.php?page=<?= e($key) ?>"><span class="nav-icon"><?= e($icon) ?></span><?= e($label) ?></a>
            <?php endif; ?>
        <?php endforeach; ?>
        <div class="sidebar-bottom"><strong><?= e($user['full_name']) ?></strong><?= e($roleNames[$user['role']] ?? $user['role']) ?><br><span><?= e($user['email']) ?></span>
            <form method="post" action="index.php" style="margin-top:13px"><?= csrf_field() ?><input type="hidden" name="action" value="logout"><button type="submit" class="button secondary small">Oturumu kapat</button></form>
        </div>
    </aside>
    <main class="main-area">
        <header class="topbar"><button class="mobile-menu" type="button" aria-label="Menüyü aç" onclick="document.getElementById('sidebar').classList.toggle('open')">☰</button><span class="topbar-label"><?= e($title) ?></span><div class="topbar-right"><span><?= e($roleNames[$user['role']] ?? $user['role']) ?></span><span class="avatar"><?= e($initial) ?></span></div></header>
        <div class="content">
            <?php if ($flashMessage): ?><div class="flash-wrap"><div class="notice <?= e($flashMessage['type']) ?>"><?= e($flashMessage['message']) ?></div></div><?php endif; ?>
            <?php
            $courseOptions = $pdo->query('SELECT c.id, c.name, c.code FROM courses c ORDER BY c.name')->fetchAll();
            $filterCourseOptions = $courseOptions;
            if ($user['role'] === 'student') {
                $filterQuery = $pdo->prepare(
                    'SELECT c.id, c.name, c.code FROM courses c
                     JOIN enrollments e ON e.course_id = c.id WHERE e.student_id = ? ORDER BY c.name'
                );
                $filterQuery->execute([$user['id']]);
                $filterCourseOptions = $filterQuery->fetchAll();
            }
            $academicOptions = $pdo->query("SELECT id, full_name FROM users WHERE role = 'academic' ORDER BY full_name")->fetchAll();

            if ($page === 'dashboard'):
                if ($user['role'] === 'student') {
                    $statsQuery = $pdo->prepare(
                        'SELECT
                            (SELECT COUNT(*) FROM enrollments WHERE student_id = ?) AS courses,
                            (SELECT COUNT(*) FROM assignments a JOIN enrollments e ON e.course_id = a.course_id AND e.student_id = ?) AS assignments,
                            (SELECT COUNT(*) FROM submissions WHERE student_id = ?) AS submitted,
                            (SELECT COUNT(*) FROM submissions WHERE student_id = ? AND score IS NOT NULL) AS graded'
                    );
                    $statsQuery->execute([$user['id'], $user['id'], $user['id'], $user['id']]);
                } else {
                    $statsQuery = $pdo->query(
                        'SELECT (SELECT COUNT(*) FROM courses) AS courses,
                                (SELECT COUNT(*) FROM assignments) AS assignments,
                                (SELECT COUNT(*) FROM submissions) AS submitted,
                                (SELECT COUNT(*) FROM submissions WHERE score IS NOT NULL) AS graded'
                    );
                }
                $stats = $statsQuery->fetch();
                $recentQuery = $pdo->prepare(
                    'SELECT s.id, s.original_name, s.submitted_at, s.score, a.title AS assignment_title, c.name AS course_name, u.full_name AS student_name
                     FROM submissions s JOIN assignments a ON a.id = s.assignment_id JOIN courses c ON c.id = a.course_id
                     JOIN users u ON u.id = s.student_id                      ' . ($user['role'] === 'student' ? 'WHERE s.student_id = ? ' : '') . '
                     ORDER BY s.submitted_at DESC LIMIT 6'
                );
                $recentQuery->execute($user['role'] === 'student' ? [$user['id']] : []);
                $recent = $recentQuery->fetchAll();
                $upcomingQuery = $pdo->prepare(
                    'SELECT a.id, a.title, a.due_at, c.name AS course_name FROM assignments a JOIN courses c ON c.id = a.course_id
                     ' . ($user['role'] === 'student' ? 'JOIN enrollments e ON e.course_id = c.id AND e.student_id = ? ' : '') . '
                     WHERE a.due_at >= datetime(\'now\') ORDER BY a.due_at ASC LIMIT 5'
                );
                $upcomingQuery->execute($user['role'] === 'student' ? [$user['id']] : []);
                $upcoming = $upcomingQuery->fetchAll();
                ?>
                <div class="page-heading"><div><span class="eyebrow">AKADEMİK ÇALIŞMA ALANI</span><h1>Merhaba, <?= e(explode(' ', $user['full_name'])[0]) ?> 👋</h1><p>Ders ve teslim durumunu tek bir yerden takip edin.</p></div></div>
                <section class="stats">
                    <?php foreach ([['Aktif ders', $stats['courses'], 'Ders alanı'], ['Toplam ödev', $stats['assignments'], 'Derslerde yayınlandı'], ['Dosya teslimi', $stats['submitted'], 'Portal üzerinden'], ['Notlandırılan', $stats['graded'], 'Akademisyen değerlendirdi']] as [$label, $value, $note]): ?>
                        <article class="stat-card"><div class="stat-label"><?= e($label) ?></div><div class="stat-number"><?= e($value) ?></div><div class="stat-note"><?= e($note) ?></div></article>
                    <?php endforeach; ?>
                </section>
                <div class="dashboard-grid">
                    <section class="card"><h2 class="card-title">Son teslim hareketleri</h2>
                        <?php if (!$recent): ?><div class="empty-state"><div class="empty-icon">⇧</div>Henüz bir dosya teslim edilmedi.</div><?php else: ?>
                            <div class="table-wrap"><table><thead><tr><th>Ödev / ders</th><?php if ($user['role'] !== 'student'): ?><th>Öğrenci</th><?php endif; ?><th>Durum</th><th>Tarih</th></tr></thead><tbody>
                                <?php foreach ($recent as $row): ?><tr><td><strong><?= e($row['assignment_title']) ?></strong><div class="subtle"><?= e($row['course_name']) ?></div></td><?php if ($user['role'] !== 'student'): ?><td><?= e($row['student_name']) ?></td><?php endif; ?><td><?= $row['score'] === null ? '<span class="pill amber">Değerlendirme bekliyor</span>' : '<span class="pill green">' . e($row['score']) . ' puan</span>' ?></td><td><?= e(format_datetime($row['submitted_at'])) ?></td></tr><?php endforeach; ?>
                            </tbody></table></div>
                        <?php endif; ?>
                    </section>
                    <section class="card"><h2 class="card-title">Yaklaşan son tarihler</h2>
                        <?php if (!$upcoming): ?><div class="empty-state"><div class="empty-icon">✓</div>Yaklaşan son teslim tarihi yok.</div><?php else: ?>
                            <?php foreach ($upcoming as $item): ?><div style="padding:12px 0;border-top:1px solid var(--line)"><strong><?= e($item['title']) ?></strong><div class="subtle"><?= e($item['course_name']) ?></div><div class="subtle" style="color:var(--green);margin-top:7px">◷ <?= e(format_datetime($item['due_at'])) ?></div></div><?php endforeach; ?>
                        <?php endif; ?>
                    </section>
                </div>
            <?php elseif ($page === 'courses'):
                $coursesQuery = $pdo->prepare(
                    'SELECT c.*, u.full_name AS instructor_name,
                     (SELECT COUNT(*) FROM enrollments e WHERE e.course_id = c.id) AS student_count,
                     EXISTS(SELECT 1 FROM enrollments e WHERE e.course_id = c.id AND e.student_id = ?) AS is_enrolled
                     FROM courses c LEFT JOIN users u ON u.id = c.instructor_id ORDER BY c.name'
                );
                $coursesQuery->execute([$user['id']]);
                $courses = $coursesQuery->fetchAll();
                ?>
                <div class="page-heading"><div><span class="eyebrow">DERS KATALOĞU</span><h1>Dersler</h1><p>Dersleri görüntüleyin, öğrenci kayıtlarını yönetin ve içerikleri keşfedin.</p></div></div>
                <?php if ($user['role'] === 'admin'): ?><div class="split" style="margin-bottom:20px"><section class="card"><h2 class="card-title">Yeni ders oluştur</h2>
                    <form method="post" action="index.php?page=courses"><?= csrf_field() ?><input type="hidden" name="action" value="course_save"><input type="hidden" name="return_page" value="courses">
                        <div class="form-grid"><div class="field"><label>Ders adı</label><input name="name" required minlength="3" maxlength="120" placeholder="Örn. İnternet Programcılığı 2"></div><div class="field"><label>Ders kodu</label><input name="code" required maxlength="20" placeholder="IP2-2026"></div><div class="field full"><label>Açıklama</label><textarea name="description" maxlength="2000"></textarea></div><div class="field full"><label>Sorumlu akademisyen</label><select name="instructor_id"><option value="0">Atanmamış</option><?php foreach ($academicOptions as $academic): ?><option value="<?= e($academic['id']) ?>"><?= e($academic['full_name']) ?></option><?php endforeach; ?></select></div></div>
                        <div class="form-actions"><button type="submit">Dersi oluştur</button></div>
                    </form></section><div class="card"><span class="eyebrow">DERS YÖNETİMİ</span><h2 class="card-title">Ders kataloğu</h2><p class="subtle">Ders kayıtları, akademisyen atamaları ve öğrenci katılımları buradan yönetilir. Bir ders silindiğinde o derse bağlı ödev ve teslimler de silinir.</p></div></div><?php endif; ?>
                <?php if (!$courses): ?><div class="card empty-state"><div class="empty-icon">▤</div>Henüz ders oluşturulmadı.</div><?php else: ?><div class="course-list">
                    <?php foreach ($courses as $course): ?><article class="course-card"><span class="course-code"><?= e($course['code']) ?></span><h3><?= e($course['name']) ?></h3><p><?= e($course['description'] ?: 'Bu ders için henüz açıklama eklenmedi.') ?></p>
                        <div class="course-footer"><span><?= e($course['instructor_name'] ?: 'Akademisyen atanmamış') ?> · <?= e($course['student_count']) ?> öğrenci</span>
                            <?php if ($user['role'] === 'student'): ?><?php if ($course['is_enrolled']): ?><span class="pill green">Kayıtlı</span><?php else: ?><form method="post" action="index.php?page=courses"><?= csrf_field() ?><input type="hidden" name="action" value="enroll"><input type="hidden" name="course_id" value="<?= e($course['id']) ?>"><button type="submit" class="small">Derse katıl</button></form><?php endif; ?>
                            <?php elseif ($user['role'] === 'admin'): ?><details><summary class="button secondary small">Düzenle</summary><form method="post" action="index.php?page=courses" class="card" style="position:absolute;z-index:2;max-width:340px;margin:6px 0;box-shadow:0 12px 30px #0002"><?= csrf_field() ?><input type="hidden" name="action" value="course_save"><input type="hidden" name="id" value="<?= e($course['id']) ?>"><input type="hidden" name="return_page" value="courses"><div class="field"><label>Ders adı</label><input name="name" value="<?= e($course['name']) ?>" required></div><div class="field"><label>Kod</label><input name="code" value="<?= e($course['code']) ?>" required></div><div class="field"><label>Açıklama</label><textarea name="description"><?= e($course['description']) ?></textarea></div><div class="field"><label>Akademisyen</label><select name="instructor_id"><option value="0">Atanmamış</option><?php foreach ($academicOptions as $academic): ?><option value="<?= e($academic['id']) ?>" <?= (int) $course['instructor_id'] === (int) $academic['id'] ? 'selected' : '' ?>><?= e($academic['full_name']) ?></option><?php endforeach; ?></select></div><button style="margin-top:10px">Kaydet</button></form></details><form method="post" action="index.php?page=courses" class="inline-form" onsubmit="return confirm('Ders ve bağlı tüm ödevler silinsin mi?')"><?= csrf_field() ?><input type="hidden" name="action" value="course_delete"><input type="hidden" name="id" value="<?= e($course['id']) ?>"><button type="submit" class="button danger small">Sil</button></form><?php endif; ?>
                        </div></article><?php endforeach; ?>
                </div><?php endif; ?>
            <?php elseif ($page === 'assignments'):
                $courseFilter = filter_var($_GET['course_id'] ?? 0, FILTER_VALIDATE_INT);
                $courseFilter = $courseFilter === false || $courseFilter < 1 ? 0 : $courseFilter;
                $assignmentsSql = 'SELECT a.*, c.name AS course_name, c.code AS course_code,
                    (SELECT COUNT(*) FROM submissions s WHERE s.assignment_id = a.id) AS submission_count'
                    . ($user['role'] === 'student' ? ', (SELECT s.id FROM submissions s WHERE s.assignment_id = a.id AND s.student_id = ?) AS submission_id,
                    (SELECT s.score FROM submissions s WHERE s.assignment_id = a.id AND s.student_id = ?) AS my_score' : '')
                    . ' FROM assignments a JOIN courses c ON c.id = a.course_id'
                    . ($user['role'] === 'student' ? ' JOIN enrollments e ON e.course_id = c.id AND e.student_id = ?' : '')
                    . ($courseFilter ? ' WHERE a.course_id = ?' : '')
                    . ' ORDER BY a.due_at ASC';
                $assignmentsQuery = $pdo->prepare($assignmentsSql);
                $assignmentParams = $user['role'] === 'student' ? [$user['id'], $user['id'], $user['id']] : [];
                if ($courseFilter) {
                    $assignmentParams[] = $courseFilter;
                }
                $assignmentsQuery->execute($assignmentParams);
                $assignments = $assignmentsQuery->fetchAll();
                ?>
                <div class="page-heading"><div><span class="eyebrow">ÖDEV TAKİBİ</span><h1>Ödevler</h1><p>Yayınlanan ödevleri, son teslim tarihlerini ve değerlendirme durumlarını takip edin.</p></div><?php if (in_array($user['role'], ['admin', 'academic'], true)): ?><a class="button" href="#new-assignment">＋ Ödev oluştur</a><?php endif; ?></div>
                <?php if (in_array($user['role'], ['admin', 'academic'], true)): ?><section class="card" id="new-assignment" style="margin-bottom:18px"><h2 class="card-title">Yeni ödev</h2><?php if (!$courseOptions): ?><div class="notice info">Ödev eklemeden önce yönetici bir ders oluşturmalıdır.</div><?php else: ?><form method="post" action="index.php?page=assignments"><?= csrf_field() ?><input type="hidden" name="action" value="assignment_save"><input type="hidden" name="return_page" value="assignments"><div class="form-grid"><div class="field"><label>Ödev başlığı</label><input name="title" required minlength="3" maxlength="160" placeholder="Dönem projesi"></div><div class="field"><label>Ders</label><select name="course_id" required><?php foreach ($courseOptions as $course): ?><option value="<?= e($course['id']) ?>"><?= e($course['code']) ?> — <?= e($course['name']) ?></option><?php endforeach; ?></select></div><div class="field"><label>Son teslim tarihi</label><input name="due_at" type="datetime-local" required min="<?= e(date('Y-m-d\TH:i')) ?>"></div><div class="field"><label>En yüksek puan</label><input name="max_score" type="number" min="1" max="1000" value="100" required></div><div class="field full"><label>Açıklama / teslim yönergesi</label><textarea name="description" maxlength="5000"></textarea></div></div><div class="form-actions"><button type="submit">Ödevi yayınla</button></div></form><?php endif; ?></section><?php endif; ?>
                <section class="card"><h2 class="card-title">Yayınlanan ödevler</h2><form class="filter-row" method="get" action="index.php"><input type="hidden" name="page" value="assignments"><select name="course_id" aria-label="Derse göre filtrele"><option value="0">Tüm dersler</option><?php foreach ($filterCourseOptions as $course): ?><option value="<?= e($course['id']) ?>" <?= $courseFilter === (int) $course['id'] ? 'selected' : '' ?>><?= e($course['code']) ?> — <?= e($course['name']) ?></option><?php endforeach; ?></select><button type="submit" class="button secondary small">Filtrele</button></form><?php if (!$assignments): ?><div class="empty-state"><div class="empty-icon">▧</div>Görüntülenecek ödev bulunmuyor.</div><?php else: ?><div class="table-wrap"><table><thead><tr><th>Ödev</th><th>Ders</th><th>Son teslim</th><th>Durum / teslim</th><th>İşlem</th></tr></thead><tbody>
                    <?php foreach ($assignments as $assignment): $isLate = new DateTimeImmutable($assignment['due_at'], new DateTimeZone('UTC')) < new DateTimeImmutable('now', new DateTimeZone('UTC')); ?><tr><td><strong><?= e($assignment['title']) ?></strong><div class="subtle"><?= e($assignment['description']) ?></div></td><td><?= e($assignment['course_code']) ?><div class="subtle"><?= e($assignment['course_name']) ?></div></td><td><?= e(format_datetime($assignment['due_at'])) ?><div class="subtle"><?= e($assignment['max_score']) ?> puan üzerinden</div></td><td><?php if ($user['role'] === 'student'): ?><?= $assignment['submission_id'] ? '<span class="pill green">Teslim edildi</span>' : ($isLate ? '<span class="pill red">Süre doldu</span>' : '<span class="pill amber">Bekliyor</span>') ?><?php if ($assignment['my_score'] !== null): ?><div class="subtle">Not: <?= e($assignment['my_score']) ?></div><?php endif; ?><?php else: ?><span class="pill"><?= e($assignment['submission_count']) ?> teslim</span><?php endif; ?></td><td><div class="action-row"><?php if ($user['role'] === 'student' && !$isLate): ?><a class="button small" href="index.php?page=submissions#assignment-<?= e($assignment['id']) ?>"><?= $assignment['submission_id'] ? 'Dosyayı güncelle' : 'Dosya yükle' ?></a><?php endif; ?>
                        <?php if (in_array($user['role'], ['admin', 'academic'], true)): ?><details><summary class="button secondary small">Düzenle</summary><form method="post" action="index.php?page=assignments" class="card" style="position:absolute;z-index:2;max-width:350px;margin:6px 0;box-shadow:0 12px 30px #0002"><?= csrf_field() ?><input type="hidden" name="action" value="assignment_save"><input type="hidden" name="id" value="<?= e($assignment['id']) ?>"><input type="hidden" name="return_page" value="assignments"><div class="field"><label>Başlık</label><input name="title" value="<?= e($assignment['title']) ?>" required></div><div class="field"><label>Ders</label><select name="course_id"><?php foreach ($courseOptions as $course): ?><option value="<?= e($course['id']) ?>" <?= (int) $course['id'] === (int) $assignment['course_id'] ? 'selected' : '' ?>><?= e($course['code']) ?> — <?= e($course['name']) ?></option><?php endforeach; ?></select></div><div class="field"><label>Son tarih</label><input name="due_at" type="datetime-local" value="<?= e(local_datetime_input($assignment['due_at'])) ?>" required></div><div class="field"><label>Tam puan</label><input name="max_score" type="number" min="1" max="1000" value="<?= e($assignment['max_score']) ?>"></div><div class="field"><label>Açıklama</label><textarea name="description"><?= e($assignment['description']) ?></textarea></div><button style="margin-top:10px">Kaydet</button></form></details><form method="post" action="index.php?page=assignments" class="inline-form" onsubmit="return confirm('Ödev ve bağlı teslimler silinsin mi?')"><?= csrf_field() ?><input type="hidden" name="action" value="assignment_delete"><input type="hidden" name="id" value="<?= e($assignment['id']) ?>"><button type="submit" class="button danger small">Sil</button></form><?php endif; ?></div></td></tr><?php endforeach; ?>
                </tbody></table></div><?php endif; ?></section>
            <?php elseif ($page === 'submissions'):
                $courseFilter = filter_var($_GET['course_id'] ?? 0, FILTER_VALIDATE_INT);
                $courseFilter = $courseFilter === false || $courseFilter < 1 ? 0 : $courseFilter;
                $submissionsSql = 'SELECT s.*, a.title AS assignment_title, a.due_at, a.max_score, c.name AS course_name, c.code AS course_code, u.full_name AS student_name
                    FROM submissions s JOIN assignments a ON a.id = s.assignment_id JOIN courses c ON c.id = a.course_id JOIN users u ON u.id = s.student_id'
                    . ' WHERE 1 = 1'
                    . ($user['role'] === 'student' ? ' AND s.student_id = ?' : '')
                    . ($courseFilter ? ' AND a.course_id = ?' : '')
                    . ' ORDER BY s.submitted_at DESC';
                $submissionsQuery = $pdo->prepare($submissionsSql);
                $submissionParams = $user['role'] === 'student' ? [$user['id']] : [];
                if ($courseFilter) {
                    $submissionParams[] = $courseFilter;
                }
                $submissionsQuery->execute($submissionParams);
                $submissions = $submissionsQuery->fetchAll();
                $pendingAssignments = [];
                if ($user['role'] === 'student') {
                    $pendingQuery = $pdo->prepare(
                        'SELECT a.id, a.title, a.due_at, c.name AS course_name FROM assignments a
                         JOIN courses c ON c.id = a.course_id JOIN enrollments e ON e.course_id = c.id AND e.student_id = ?
                         LEFT JOIN submissions s ON s.assignment_id = a.id AND s.student_id = ?
                         WHERE a.due_at >= datetime(\'now\') AND s.id IS NULL ORDER BY a.due_at'
                    );
                    $pendingQuery->execute([$user['id'], $user['id']]);
                    $pendingAssignments = $pendingQuery->fetchAll();
                }
                ?>
                <div class="page-heading"><div><span class="eyebrow">DOSYA VE DEĞERLENDİRME</span><h1>Teslimler</h1><p>Ödev dosyalarını güvenli biçimde yükleyin veya akademik değerlendirmeleri inceleyin.</p></div></div>
                <?php if ($user['role'] === 'student' && $pendingAssignments): ?><section class="card" style="margin-bottom:18px"><h2 class="card-title">Teslim bekleyen ödevler</h2><div class="table-wrap"><table><thead><tr><th>Ödev</th><th>Ders</th><th>Son teslim</th><th>Dosya yükle</th></tr></thead><tbody>
                    <?php foreach ($pendingAssignments as $item): ?><tr id="assignment-<?= e($item['id']) ?>"><td><strong><?= e($item['title']) ?></strong></td><td><?= e($item['course_name']) ?></td><td><?= e(format_datetime($item['due_at'])) ?></td><td><form method="post" enctype="multipart/form-data" action="index.php?page=submissions" class="action-row"><?= csrf_field() ?><input type="hidden" name="action" value="submission_save"><input type="hidden" name="assignment_id" value="<?= e($item['id']) ?>"><input type="file" name="submission_file" accept=".pdf,.zip,application/pdf,application/zip" required><button type="submit" class="small">Teslim et</button></form><div class="subtle">PDF veya ZIP · en fazla 20 MB</div></td></tr><?php endforeach; ?>
                </tbody></table></div></section><?php endif; ?>
                <section class="card"><h2 class="card-title"><?= $user['role'] === 'student' ? 'Teslim geçmişim' : 'Öğrenci teslimleri' ?></h2><form class="filter-row" method="get" action="index.php"><input type="hidden" name="page" value="submissions"><select name="course_id" aria-label="Derse göre filtrele"><option value="0">Tüm dersler</option><?php foreach ($filterCourseOptions as $course): ?><option value="<?= e($course['id']) ?>" <?= $courseFilter === (int) $course['id'] ? 'selected' : '' ?>><?= e($course['code']) ?> — <?= e($course['name']) ?></option><?php endforeach; ?></select><button type="submit" class="button secondary small">Filtrele</button></form><?php if (!$submissions): ?><div class="empty-state"><div class="empty-icon">⇧</div>Henüz teslim kaydı bulunmuyor.</div><?php else: ?><div class="table-wrap"><table><thead><tr><th>Ödev / ders</th><?php if ($user['role'] !== 'student'): ?><th>Öğrenci</th><?php endif; ?><th>Dosya</th><th>Teslim zamanı</th><th>Not / değerlendirme</th><?php if (in_array($user['role'], ['admin', 'academic'], true)): ?><th>Notlandırma</th><?php else: ?><th>İşlem</th><?php endif; ?></tr></thead><tbody>
                    <?php foreach ($submissions as $submission): ?><tr><td><strong><?= e($submission['assignment_title']) ?></strong><div class="subtle"><?= e($submission['course_code']) ?> · <?= e($submission['course_name']) ?></div></td><?php if ($user['role'] !== 'student'): ?><td><?= e($submission['student_name']) ?></td><?php endif; ?><td><a class="submission-file" href="index.php?download=<?= e($submission['id']) ?>">↧ <?= e($submission['original_name']) ?></a><div class="subtle"><?= e(max(1, (int) ceil($submission['file_size'] / 1024))) ?> KB</div></td><td><?= e(format_datetime($submission['submitted_at'])) ?></td><td><?php if ($submission['score'] === null): ?><span class="pill amber">Bekliyor</span><?php else: ?><span class="pill green"><?= e($submission['score']) ?> / <?= e($submission['max_score']) ?></span><div class="subtle"><?= e($submission['feedback'] ?: 'Geri bildirim eklenmedi.') ?></div><?php endif; ?></td>
                        <?php if (in_array($user['role'], ['admin', 'academic'], true)): ?><td><form method="post" action="index.php?page=submissions" class="grade-form"><?= csrf_field() ?><input type="hidden" name="action" value="submission_grade"><input type="hidden" name="id" value="<?= e($submission['id']) ?>"><input type="number" step="0.5" min="0" max="<?= e($submission['max_score']) ?>" name="score" value="<?= e($submission['score']) ?>" placeholder="Puan" required aria-label="Puan"><textarea name="feedback" maxlength="3000" placeholder="Geri bildirim" aria-label="Geri bildirim"><?= e($submission['feedback']) ?></textarea><button type="submit" class="small">Kaydet</button></form></td><?php else: ?><td><?php if (new DateTimeImmutable($submission['due_at'], new DateTimeZone('UTC')) >= new DateTimeImmutable('now', new DateTimeZone('UTC'))): ?><form method="post" enctype="multipart/form-data" action="index.php?page=submissions" class="action-row" style="margin-bottom:7px"><?= csrf_field() ?><input type="hidden" name="action" value="submission_save"><input type="hidden" name="assignment_id" value="<?= e($submission['assignment_id']) ?>"><input type="file" name="submission_file" accept=".pdf,.zip,application/pdf,application/zip" required><button type="submit" class="button secondary small">Dosyayı güncelle</button></form><form method="post" action="index.php?page=submissions" class="inline-form" onsubmit="return confirm('Bu teslim silinsin mi?')"><?= csrf_field() ?><input type="hidden" name="action" value="submission_delete"><input type="hidden" name="id" value="<?= e($submission['id']) ?>"><button type="submit" class="button danger small">Teslimi sil</button></form><?php else: ?><span class="subtle">Son tarih geçti</span><?php endif; ?></td><?php endif; ?></tr><?php endforeach; ?>
                </tbody></table></div><?php endif; ?></section>
            <?php elseif ($page === 'users'):
                require_role(['admin']);
                $users = $pdo->query('SELECT id, full_name, email, role, created_at FROM users ORDER BY full_name')->fetchAll();
                ?>
                <div class="page-heading"><div><span class="eyebrow">ERİŞİM VE HESAPLAR</span><h1>Kullanıcılar</h1><p>Öğrenci ve akademisyen hesapları ile portal yetkilerini yönetin.</p></div></div>
                <div class="split"><section class="card"><h2 class="card-title">Yeni hesap oluştur</h2><form method="post" action="index.php?page=users"><?= csrf_field() ?><input type="hidden" name="action" value="user_save"><input type="hidden" name="return_page" value="users"><div class="field"><label>Ad soyad</label><input name="full_name" required minlength="2" maxlength="120"></div><div class="field" style="margin-top:12px"><label>E-posta</label><input name="email" type="email" required maxlength="190"></div><div class="field" style="margin-top:12px"><label>Rol</label><select name="role"><option value="student">Öğrenci</option><option value="academic">Akademisyen</option><option value="admin">Yönetici</option></select></div><div class="field" style="margin-top:12px"><label>Geçici şifre (en az 10 karakter)</label><input name="password" type="password" minlength="10" required autocomplete="new-password"></div><div class="form-actions"><button type="submit">Hesap oluştur</button></div></form></section>
                    <section class="card"><h2 class="card-title">Kayıtlı kullanıcılar <span class="pill"><?= count($users) ?> hesap</span></h2><div class="table-wrap"><table><thead><tr><th>Kullanıcı</th><th>Rol</th><th>Kayıt</th><th>İşlemler</th></tr></thead><tbody>
                        <?php foreach ($users as $account): ?><tr><td><strong><?= e($account['full_name']) ?></strong><div class="subtle"><?= e($account['email']) ?></div></td><td><span class="pill <?= $account['role'] === 'admin' ? 'green' : '' ?>"><?= e($roleNames[$account['role']] ?? $account['role']) ?></span></td><td><?= e(date('d.m.Y', strtotime($account['created_at']))) ?></td><td><details><summary class="button secondary small">Düzenle</summary><form method="post" action="index.php?page=users" class="card" style="position:absolute;z-index:2;max-width:300px;margin:6px 0;box-shadow:0 12px 30px #0002"><?= csrf_field() ?><input type="hidden" name="action" value="user_save"><input type="hidden" name="id" value="<?= e($account['id']) ?>"><input type="hidden" name="return_page" value="users"><div class="field"><label>Ad soyad</label><input name="full_name" value="<?= e($account['full_name']) ?>" required></div><div class="field"><label>E-posta</label><input name="email" type="email" value="<?= e($account['email']) ?>" required></div><div class="field"><label>Rol</label><select name="role"><?php foreach ($roleNames as $role => $roleName): ?><option value="<?= e($role) ?>" <?= $account['role'] === $role ? 'selected' : '' ?>><?= e($roleName) ?></option><?php endforeach; ?></select></div><div class="field"><label>Yeni şifre (isteğe bağlı)</label><input name="password" type="password" minlength="10" autocomplete="new-password"></div><button style="margin-top:10px">Kaydet</button></form></details><?php if ((int) $account['id'] !== (int) $user['id']): ?><form method="post" action="index.php?page=users" class="inline-form" onsubmit="return confirm('Kullanıcı hesabı silinsin mi?')"><?= csrf_field() ?><input type="hidden" name="action" value="user_delete"><input type="hidden" name="id" value="<?= e($account['id']) ?>"><button type="submit" class="button danger small">Sil</button></form><?php endif; ?></td></tr><?php endforeach; ?>
                    </tbody></table></div></section>
                </div>
            <?php endif; ?>
            <div class="copyright">Dicle Üniversitesi Ergani MYO · İnternet Programcılığı 2 · 2026–2027 Güz</div>
        </div>
    </main>
</div>
</body>
</html>
