<?php

it('checks if check-print-jobs endpoints handles get_linux_thumb correctly', function () {
    $scriptPath = __DIR__ . '/../../api/check-print-jobs.php';

    // Create a unique dummy thumbnail
    $tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dupli_thumbnails';
    if (!is_dir($tempDir)) {
        mkdir($tempDir, 0777, true);
    }
    $dummyThumbName = 'dummy_' . uniqid('', true) . '.png';
    $dummyThumb = $tempDir . DIRECTORY_SEPARATOR . $dummyThumbName;
    file_put_contents($dummyThumb, 'dummy image content');

    try {
        $payload = [
            'method' => 'GET',
            'get' => ['get_linux_thumb' => $dummyThumbName],
            'server' => [
                'HTTP_ORIGIN' => 'http://localhost:8000'
            ]
        ];

        $command = escapeshellarg(PHP_BINARY) . ' ' .
            escapeshellarg(__DIR__ . '/../helpers/run_endpoint.php') . ' ' .
            escapeshellarg($scriptPath) . ' ' .
            escapeshellarg(base64_encode(json_encode($payload)));

        $output = [];
        $exitCode = 0;
        exec($command, $output, $exitCode);

        expect($exitCode)->toBe(0);

        $responseStr = implode("\n", $output);
        expect($responseStr)->toContain('dummy image content');
    } finally {
        if (file_exists($dummyThumb)) {
            @unlink($dummyThumb);
        }
    }
});

it('calcule le prix exact sur update_job_analysis et empêche toute régression par une réanalyse dégradée', function () {
    [$dbPath, $pdo, $dataDir] = create_test_sqlite_database();
    configure_sqlite_conf($dbPath);

    try {
        seed_check_print_jobs_schema($pdo);

        $pdo->exec("INSERT INTO photocopieurs (id, marque, modele, type_encre, actif) VALUES (1, 'comcolor', 'comcolor', 'encre', 1)");
        $pdo->exec("INSERT INTO printer_mappings (system_printer_name, machine_type, machine_id) VALUES ('RISO ComColor FW5230', 'photocop', 1)");
        $pdo->exec("INSERT INTO papier (id, prix) VALUES (1, 0.006)");
        $stmtPrix = $pdo->prepare("INSERT INTO prix (machine_type, machine_id, type, unite, pack) VALUES ('photocop', 1, ?, ?, 140)");
        $stmtPrix->execute(['bleue', 0.006]);
        $stmtPrix->execute(['jaune', 0.006]);
        $stmtPrix->execute(['rouge', 0.006]);
        $stmtPrix->execute(['noire', 0.01]);

        $now = date('Y-m-d H:i:s');
        $pdo->exec("
            INSERT INTO print_jobs (
                id, job_id, document, document_display_name, printer_name, status,
                total_pages, copies, duplex, paper_size, color_mode, fill_rate,
                thumbnail_url, calculated_price, timestamp, created_at
            ) VALUES (
                1, '2', 'A9ugw925_1p5hmak_a08.tmp.pdf', 'A9ugw925_1p5hmak_a08.tmp.pdf',
                'RISO ComColor FW5230', '8208', 1, 300, 1, 'A4', 'Color', 0, '', 0, '$now', '$now'
            )
        ");

        // 1. Première analyse complète réussie (2 pages détectées, encrage moyen 26.2%, miniature générée)
        $firstOutput = execute_routed_endpoint('check_print_jobs', [
            'method' => 'POST',
            'post' => [
                'action' => 'update_job_analysis',
                'id' => 1,
                'job_id' => 2,
                'printer_name' => 'RISO ComColor FW5230',
                'thumbnail_url' => '/thumbnails/job_1/page_0.png',
                'fill_rate' => 26.2,
                'is_grayscale' => false,
                'total_pages' => 2,
                'is_duplex' => true,
                'paper_size' => 'A4',
            ],
            'session' => ['user' => '1', '_migrations_checked' => true],
            'conf' => $GLOBALS['conf'],
            'env' => ['DUPLICATOR_DB_PATH' => $dbPath],
        ]);

        $firstJson = json_decode($firstOutput, true);
        expect($firstJson)->toBeArray();
        expect($firstJson['success'] ?? false)->toBeTrue();

        $stmt1 = $pdo->query("SELECT * FROM print_jobs WHERE id = 1");
        $jobAfterFirst = $stmt1->fetch(PDO::FETCH_ASSOC);
        $stmt1->closeCursor();
        $stmt1 = null;
        expect(intval($jobAfterFirst['total_pages']))->toBe(2);
        expect(floatval($jobAfterFirst['fill_rate']))->toEqualWithDelta(26.2, 0.001);
        expect($jobAfterFirst['color_mode'])->toBe('Color');
        expect($jobAfterFirst['thumbnail_url'])->toBe('/thumbnails/job_1/page_0.png');
        expect(floatval($jobAfterFirst['calculated_price']))->toEqualWithDelta(7.63, 0.001);

        // 2. Seconde réanalyse dégradée (conversion échouée -> sans thumbnail_url, total_pages=1 du spouleur, fill_rate=27.71 ou 0)
        $secondOutput = execute_routed_endpoint('check_print_jobs', [
            'method' => 'POST',
            'post' => [
                'action' => 'update_job_analysis',
                'id' => 1,
                'job_id' => 2,
                'printer_name' => 'RISO ComColor FW5230',
                'thumbnail_url' => '',
                'fill_rate' => 27.71,
                'is_grayscale' => true,
                'total_pages' => 1,
                'is_duplex' => true,
                'paper_size' => 'A4',
            ],
            'session' => ['user' => '1', '_migrations_checked' => true],
            'conf' => $GLOBALS['conf'],
            'env' => ['DUPLICATOR_DB_PATH' => $dbPath],
        ]);

        $secondJson = json_decode($secondOutput, true);
        expect($secondJson)->toBeArray();
        expect($secondJson['success'] ?? false)->toBeTrue();

        $stmt2 = $pdo->query("SELECT * FROM print_jobs WHERE id = 1");
        $jobAfterSecond = $stmt2->fetch(PDO::FETCH_ASSOC);
        $stmt2->closeCursor();
        $stmt2 = null;
        expect(intval($jobAfterSecond['total_pages']))->toBe(2);
        expect(floatval($jobAfterSecond['fill_rate']))->toEqualWithDelta(26.2, 0.001);
        expect($jobAfterSecond['color_mode'])->toBe('Color');
        expect($jobAfterSecond['thumbnail_url'])->toBe('/thumbnails/job_1/page_0.png');
        expect(floatval($jobAfterSecond['calculated_price']))->toEqualWithDelta(7.63, 0.001);
    } finally {
        $stmtPrix = null;
        $stmt1 = null;
        $stmt2 = null;
        $pdo = null;
        gc_collect_cycles();
        cleanup_test_data_dir($dataDir ?? null);
    }
});

it('enregistre un nouveau job via print-notification sans erreur lastInsertId', function () {
    [$dbPath, $pdo, $dataDir] = create_test_sqlite_database();
    configure_sqlite_conf($dbPath);

    try {
        seed_check_print_jobs_schema($pdo);

        $result = run_endpoint('api/print-notification.php', [], [
            'DUPLICATOR_DB_PATH' => $dbPath,
        ], [
            'jobId' => 42,
            'document' => 'tract_test.pdf',
            'printerName' => 'RISO ComColor FW5230',
            'status' => '8',
            'totalPages' => 2,
            'copies' => 300,
            'duplex' => true,
            'paperSize' => 'A4',
            'colorMode' => 'Color',
            'timestamp' => '2026-12-02T10:15:13.615Z',
            'timeSubmitted' => '2026-12-02T10:15:13.615Z',
            'eventType' => 'job_detected',
            'platform' => 'win32',
        ]);

        expect($result)->toBeArray();
        expect($result['success'] ?? false)->toBeTrue();
        expect(intval($result['id'] ?? 0))->toBeGreaterThan(0);

        $stmt = $pdo->query("SELECT * FROM print_jobs WHERE id = " . intval($result['id']));
        $inserted = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        $stmt = null;
        expect($inserted)->not->toBeFalse();
        expect($inserted['document'])->toBe('tract_test.pdf');
        expect(intval($inserted['total_pages']))->toBe(2);
        expect(intval($inserted['copies']))->toBe(300);
    } finally {
        $stmt = null;
        $pdo = null;
        gc_collect_cycles();
        cleanup_test_data_dir($dataDir ?? null);
    }
});

function cleanup_test_data_dir(?string $dataDir): void
{
    if (!$dataDir || !is_dir($dataDir)) {
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dataDir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );

    foreach ($iterator as $item) {
        if ($item->isDir()) {
            rmdir($item->getPathname());
        } else {
            unlink($item->getPathname());
        }
    }

    rmdir($dataDir);
}

function seed_check_print_jobs_schema(PDO $pdo): void
{
    $pdo->exec('DROP TABLE IF EXISTS print_jobs');
    $pdo->exec('CREATE TABLE print_jobs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        job_id TEXT NOT NULL,
        job_uuid TEXT,
        document TEXT NOT NULL,
        document_full_path TEXT,
        document_display_name TEXT,
        owner TEXT,
        printer_name TEXT NOT NULL,
        status TEXT NOT NULL DEFAULT "pending",
        pages_printed INTEGER DEFAULT 0,
        total_pages INTEGER DEFAULT 1,
        size INTEGER DEFAULT 0,
        time_submitted TEXT,
        event_type TEXT,
        timestamp TEXT NOT NULL,
        created_at TEXT DEFAULT CURRENT_TIMESTAMP,
        duplex INTEGER DEFAULT 0,
        paper_size TEXT DEFAULT "A4",
        color_mode TEXT DEFAULT "Monochrome",
        copies INTEGER DEFAULT 1,
        fill_rate REAL DEFAULT 0,
        thumbnail_url TEXT,
        session_id INTEGER,
        calculated_price REAL DEFAULT 0,
        machine_type TEXT,
        machine_id INTEGER,
        machine_name TEXT,
        contact TEXT,
        staged INTEGER DEFAULT 0
    )');

    $pdo->exec('CREATE TABLE IF NOT EXISTS recorded_print_jobs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        job_id TEXT NOT NULL,
        printer_name TEXT NOT NULL,
        print_job_id INTEGER,
        job_uuid TEXT,
        recorded_at TEXT DEFAULT CURRENT_TIMESTAMP
    )');

    $pdo->exec('CREATE TABLE IF NOT EXISTS printer_mappings (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        system_printer_name TEXT NOT NULL UNIQUE,
        machine_type TEXT NOT NULL,
        machine_id INTEGER NOT NULL
    )');

    $pdo->exec('CREATE TABLE IF NOT EXISTS prix (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        machine_type TEXT NOT NULL,
        machine_id INTEGER NOT NULL,
        type TEXT NOT NULL,
        unite REAL NOT NULL,
        pack REAL DEFAULT 0
    )');

    $pdo->exec('CREATE TABLE IF NOT EXISTS papier (
        id INTEGER PRIMARY KEY,
        prix REAL NOT NULL
    )');
}
