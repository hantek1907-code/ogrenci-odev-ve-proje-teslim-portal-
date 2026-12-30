<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/database.php';

$schema = file_get_contents(dirname(__DIR__) . '/database/schema.sql');
if ($schema === false) {
    fwrite(STDERR, "Veritabanı şeması okunamadı.\n");
    exit(1);
}

$pdo = db();
$pdo->exec($schema);
echo "Veritabanı tabloları hazır.\n";

if ($argc > 1 && $argv[1] === '--demo') {
    $pdo->beginTransaction();
    try {
        $users = [
            ['Portal Yöneticisi', 'admin@example.test', 'Admin123!', 'admin'],
            ['Örnek Akademisyen', 'akademisyen@example.test', 'Akademisyen123!', 'academic'],
            ['Örnek Öğrenci', 'ogrenci@example.test', 'Ogrenci123!', 'student'],
        ];
        $insertUser = $pdo->prepare(
            'INSERT OR IGNORE INTO users (full_name, email, password_hash, role) VALUES (?, ?, ?, ?)'
        );
        foreach ($users as [$name, $email, $password, $role]) {
            $insertUser->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT), $role]);
        }

        $academicId = (int) $pdo->query("SELECT id FROM users WHERE email = 'akademisyen@example.test'")->fetchColumn();
        $studentId = (int) $pdo->query("SELECT id FROM users WHERE email = 'ogrenci@example.test'")->fetchColumn();
        $insertCourse = $pdo->prepare(
            'INSERT OR IGNORE INTO courses (name, code, description, instructor_id) VALUES (?, ?, ?, ?)'
        );
        $insertCourse->execute([
            'İnternet Programcılığı 2',
            'IP2-2026',
            'Web uygulamaları geliştirme, veri tabanı kullanımı ve güvenli kodlama.',
            $academicId,
        ]);
        $courseId = (int) $pdo->query("SELECT id FROM courses WHERE code = 'IP2-2026'")->fetchColumn();
        $enrollment = $pdo->prepare('INSERT OR IGNORE INTO enrollments (student_id, course_id) VALUES (?, ?)');
        $enrollment->execute([$studentId, $courseId]);

        $insertAssignment = $pdo->prepare(
            'INSERT INTO assignments (course_id, title, description, due_at, max_score, created_by)
             SELECT ?, ?, ?, ?, ?, ?
             WHERE NOT EXISTS (SELECT 1 FROM assignments WHERE course_id = ? AND title = ?)'
        );
        $insertAssignment->execute([
            $courseId,
            'Dönem projesi taslağı',
            'Proje amacınızı, temel gereksinimleri ve kullanacağınız teknolojileri açıklayan PDF veya ZIP dosyasını yükleyin.',
            gmdate('Y-m-d H:i:s', time() + 30 * 86400),
            100,
            $academicId,
            $courseId,
            'Dönem projesi taslağı',
        ]);
        $pdo->commit();
        echo "Örnek yönetici, akademisyen, öğrenci, ders ve ödev eklendi.\n";
    } catch (Throwable $exception) {
        $pdo->rollBack();
        throw $exception;
    }
}
