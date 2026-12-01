<?php
    if (
    ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' &&
    (isset($_POST['export']) || isset($_POST['export_answers']))
    ) {
    ob_start();
    }

    session_start();

    // --- 1. MULTI-USER AUTHENTICATION / STORAGE ---
    // All application logic remains in this single PHP file. User accounts are stored
    // as password-hashed records in a small JSON file created automatically under /data.
    function h($value): string
    {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }

    $dataRoot = __DIR__ . '/data';
    if (! is_dir($dataRoot)) {
    mkdir($dataRoot, 0755, true);
    }
    $userFile = $dataRoot . '/users.json';

    function loadUsers(): array
    {
    global $userFile;
    if (! file_exists($userFile)) {
        return [];
    }

    $data = json_decode((string) file_get_contents($userFile), true);
    return is_array($data) ? $data : [];
    }

    function saveUsers(array $users): void
    {
    global $userFile;
    $tmp = $userFile . '.tmp';
    if (file_put_contents($tmp, json_encode(array_values($users), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX) === false) {
        throw new RuntimeException('Cannot write the user database. Ensure the data folder is writable.');
    }
    if (! rename($tmp, $userFile)) {
        @unlink($tmp);
        throw new RuntimeException('Cannot update the user database. Ensure the data folder is writable.');
    }
    }

    $settingsFile = $dataRoot . '/settings.json';

    function loadAppSettings(): array
    {
    global $settingsFile;
    $defaults = [
        'allow_basket_question_edit' => true,
    ];
    if (! file_exists($settingsFile)) {
        return $defaults;
    }

    $data = json_decode((string) file_get_contents($settingsFile), true);
    return is_array($data) ? array_merge($defaults, $data) : $defaults;
    }

    function saveAppSettings(array $settings): void
    {
    global $settingsFile;
    $tmp = $settingsFile . '.tmp';
    if (file_put_contents($tmp, json_encode($settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX) === false) {
        throw new RuntimeException('Cannot write settings file. Ensure the data folder is writable.');
    }
    if (! rename($tmp, $settingsFile)) {
        @unlink($tmp);
        throw new RuntimeException('Cannot update settings file. Ensure the data folder is writable.');
    }
    }

    function canEditBasketQuestions(): bool
    {
    if (isAdmin()) {
        return true;
    }

    $settings = loadAppSettings();
    return ! empty($settings['allow_basket_question_edit']);
    }

    if (! file_exists($userFile)) {
    saveUsers([[
        'id'            => 1,
        'username'      => 'admin',
        'password_hash' => password_hash('admin123', PASSWORD_DEFAULT),
        'display_name'  => 'Administrator',
        'subject'       => 'All Subjects',
        'role'          => 'admin',
        'folder_key'    => 'admin',
        'active'        => 1,
        'created_at'    => date('Y-m-d H:i:s'),
    ]]);
    }

    function currentUser(): ?array
    {
    $id = (int) ($_SESSION['user_id'] ?? 0);
    if ($id <= 0) {
        return null;
    }

    foreach (loadUsers() as $user) {
        if ((int) ($user['id'] ?? 0) === $id && ! empty($user['active'])) {
            return $user;
        }

    }
    return null;
    }

    function isAdmin(): bool
    {
    return ($_SESSION['role'] ?? '') === 'admin';
    }

    function safeFolderKey(string $value): string
    {
    $value = strtolower(trim($value));
    $value = preg_replace('/[^a-z0-9_-]+/', '_', $value);
    $value = trim($value, '_-');
    return $value !== '' ? $value : 'teacher';
    }

    function teacherUsers(): array
    {
    $users = array_filter(loadUsers(), fn($u) => ($u['role'] ?? '') === 'teacher');
    usort($users, fn($a, $b) => strcasecmp((string) $a['display_name'], (string) $b['display_name']));
    return array_values($users);
    }

    function userById(int $id): ?array
    {
    foreach (loadUsers() as $u) {
        if ((int) ($u['id'] ?? 0) === $id && ! empty($u['active'])) {
            return $u;
        }

    }
    return null;
    }

    function findUserByUsername(string $username): ?array
    {
    foreach (loadUsers() as $u) {
        if (strcasecmp((string) ($u['username'] ?? ''), $username) === 0 && ! empty($u['active'])) {
            return $u;
        }

    }
    return null;
    }

    // --- 2. LOGOUT LOGIC ---
    if (isset($_GET['logout'])) {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }
    session_destroy();
    header("Location: " . basename($_SERVER['PHP_SELF']));
    exit;
    }

    // --- 3. LOGIN PROCESSING ---
    $login_error = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['do_login'])) {
    $username = trim((string) ($_POST['username'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    $user     = findUserByUsername($username);

    if ($user && password_verify($password, $user['password_hash'])) {
        session_regenerate_id(true);
        $_SESSION['is_authenticated'] = true;
        $_SESSION['user_id']          = (int) $user['id'];
        $_SESSION['username']         = $user['username'];
        $_SESSION['display_name']     = $user['display_name'];
        $_SESSION['role']             = $user['role'];
        $_SESSION['subject']          = $user['subject'];
        $_SESSION['teacher_id']       = $user['folder_key'];
        $_SESSION['active_owner_id']  = (int) $user['id'];
        // Never carry another account's selected bank, basket or paper configuration.
        unset(
            $_SESSION['selected_bank'],
            $_SESSION['creating_new_bank'],
            $_SESSION['basket'],
            $_SESSION['doc_config'],
            $_SESSION['section_order'],
            $_SESSION['section_heading']
        );
        $_SESSION['basket'] = [];
        header("Location: " . basename($_SERVER['PHP_SELF']));
        exit;
    } else {
        $login_error = 'Invalid credentials. Please try again.';
    }
    }

    // --- 4. RENDER LOGIN SCREEN IF NOT AUTHENTICATED ---
    if (empty($_SESSION['is_authenticated']) || ! currentUser()) {
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Login - Question Paper Generator</title>
        <link rel="icon" type="image/svg+xml" href="favicon.svg">
        <link rel="alternate icon" type="image/x-icon" href="favicon.ico">
        <style>
            body { font-family: Cambria, "Cambria Math", serif; background: #f6f7f9; display: flex; justify-content: center; align-items: center; height: 100vh; margin: 0; }
            .login-box { background: #fff; padding: 30px; border-radius: 8px; box-shadow: 0 4px 15px rgba(0,0,0,0.1); width: 100%; max-width: 350px; text-align: center; }
            .login-box h2 { margin-top: 0; color: #333; margin-bottom: 20px; }
            .login-box input { width: 100%; padding: 10px; margin: 10px 0; border: 1px solid #ccc; border-radius: 4px; box-sizing: border-box; font-size: 15px; font-family: Cambria, serif; }
            .login-box button { width: 100%; padding: 10px; background: #1976d2; color: #fff; border: none; border-radius: 4px; font-size: 16px; cursor: pointer; font-weight: bold; margin-top: 10px; font-family: Cambria, serif; }
            .login-box button:hover { background: #1565c0; }
            .error { color: #c62828; font-size: 14px; margin-bottom: 10px; background: #f8d7da; padding: 8px; border-radius: 4px; }
        </style>
    </head>
    <body>
        <div class="login-box">
            <h2>St. Paul's QP Generator</h2>
            <?php if ($login_error): ?><div class="error"><?php echo h($login_error) ?></div><?php endif; ?>
            <form method="post">
                <input type="text" name="username" placeholder="Username" required autofocus>
                <input type="password" name="password" placeholder="Password" required>
                <button type="submit" name="do_login">Teacher Login</button>
            </form>
        </div>
    </body>
    </html>
    <?php
        exit;
        }

        require 'vendor/autoload.php';

        use PhpOffice\PhpSpreadsheet\IOFactory;
        use PhpOffice\PhpSpreadsheet\Spreadsheet;
        use PhpOffice\PhpSpreadsheet\Style\Fill;
        use PhpOffice\PhpWord\ComplexType\TblWidth;
        use PhpOffice\PhpWord\IOFactory as WordIOFactory;
        use PhpOffice\PhpWord\PhpWord;
        use PhpOffice\PhpWord\Settings as WordSettings;
        use PhpOffice\PhpWord\Element\Table as WordTable;
        use PhpOffice\PhpWord\Element\TextRun as WordTextRun;
        use PhpOffice\PhpWord\Shared\Html as WordHtml;
        use PhpOffice\PhpWord\Style\Paragraph as WordParagraph;
        use PhpOffice\PhpWord\Style\Table as WordTableStyle;
        use PhpOffice\PhpWord\SimpleType\Jc;

        $loggedInUser = currentUser();
        if (! $loggedInUser) {
            $_SESSION = [];
            header('Location: ' . basename($_SERVER['PHP_SELF']));
            exit;
        }

        $allQuestionBanksRoot = __DIR__ . '/question_banks';
        $allSavedPapersRoot   = __DIR__ . '/saved_papers';
        if (! is_dir($allQuestionBanksRoot)) {
            mkdir($allQuestionBanksRoot, 0755, true);
        }

        if (! is_dir($allSavedPapersRoot)) {
            mkdir($allSavedPapersRoot, 0755, true);
        }

        // Prevent direct browser downloads of user accounts, Excel banks and saved JSON papers
        // when the app is hosted inside XAMPP/Apache. (The PHP app reads these files server-side.)
        foreach ([$dataRoot, $allQuestionBanksRoot, $allSavedPapersRoot] as $protectedDir) {
            $denyFile = $protectedDir . '/.htaccess';
            if (! file_exists($denyFile)) {
                @file_put_contents($denyFile, "Require all denied\n");
            }
        }

        // Teachers are permanently restricted to their own folder. Administrators may select
        // a teacher to work with, but the selected owner is always resolved server-side.
        $previousOwnerId = isAdmin()
            ? (int) ($_SESSION['active_owner_id'] ?? $loggedInUser['id'])
            : (int) $loggedInUser['id'];
        $activeOwnerId = $previousOwnerId;

        if (isAdmin() && (isset($_GET['owner']) || isset($_POST['owner']))) {
            $requestedOwnerId = (int) ($_GET['owner'] ?? $_POST['owner']);
            if ($requestedOwnerId === (int) $loggedInUser['id']) {
                // Administrator / Own workspace
                $activeOwnerId = (int) $loggedInUser['id'];
            } else {
                $requestedOwner = userById($requestedOwnerId);
                if ($requestedOwner && $requestedOwner['role'] === 'teacher') {
                    $activeOwnerId = (int) $requestedOwner['id'];
                }
            }
        }

        if (isAdmin()) {
            // When the administrator switches to a different teacher workspace, clear any
            // previously selected bank, basket questions, and paper configuration.
            if ($activeOwnerId !== $previousOwnerId) {
                unset(
                    $_SESSION['selected_bank'],
                    $_SESSION['creating_new_bank'],
                    $_SESSION['basket'],
                    $_SESSION['doc_config'],
                    $_SESSION['section_order'],
                    $_SESSION['section_heading']
                );
                $_SESSION['basket']          = [];
                $_SESSION['active_owner_id'] = $activeOwnerId;

                if ($_SERVER['REQUEST_METHOD'] === 'GET') {
                    header('Location: ' . basename($_SERVER['PHP_SELF']));
                    exit;
                }
            }
            $_SESSION['active_owner_id'] = $activeOwnerId;
        }

        $activeOwner       = userById($activeOwnerId) ?: $loggedInUser;
        $bankFolder        = $allQuestionBanksRoot . '/' . safeFolderKey($activeOwner['folder_key']);
        $savedPapersFolder = $allSavedPapersRoot . '/' . safeFolderKey($activeOwner['folder_key']);
        if (! is_dir($bankFolder)) {
            mkdir($bankFolder, 0755, true);
        }

        if (! is_dir($savedPapersFolder)) {
            mkdir($savedPapersFolder, 0755, true);
        }

        // App configuration constants
        define('APP_VERSION', 'v3.0');
        define('SCHOOL_NAME', "St. Paul's English School");
        define('ADDRESS', "NSD Compound, Savalanga Road");
        define('CITY_NAME', "Shivamogga");

        /*
|--------------------------------------------------------------------------
| FINE-TUNED QUESTION PAPER GENERATOR (DYNAMIC COLUMNS & CKEDITOR SUPPORT)
|--------------------------------------------------------------------------
*/

        /**
         * Sanitizes HTML from CKEditor so only safe formatting tags are stored and rendered.
         */
        function sanitizeQuestionHtml(string $text): string
        {
            $text = trim($text);
            if ($text === '') {
                return '';
            }

            $allowedTags = '<p><br><b><strong><i><em><u><s><sub><sup><ul><ol><li><table><thead><tbody><tr><th><td><blockquote><span><h1><h2><h3><h4><figure><figcaption><img>';
            $clean       = strip_tags($text, $allowedTags);

            // Strip any inline on* event handlers or javascript: URLs
            $clean = preg_replace('/\s+on[a-z]+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $clean) ?? $clean;
            $clean = preg_replace('/javascript\s*:/i', '', $clean) ?? $clean;

            // Only allow embedded data images so
            // externally supplied image URLs cannot be stored in question text.
            $clean = preg_replace_callback('/<img\b([^>]*)>/i', function ($m) {
                $attrs = $m[1];
                if (preg_match('/\bsrc\s*=\s*[\"\'](data:image\/[^;]+;base64,[^\"\']+)[\"\']/i', $attrs, $srcMatch)) {
                    $src = $srcMatch[1];
                    $alt = '';
                    if (preg_match('/\balt\s*=\s*[\"\']([^\"\']*)[\"\']/i', $attrs, $altMatch)) {
                        $alt = h($altMatch[1]);
                    }
                    return '<img src="' . $src . '" alt="' . $alt . '">';
                }
                return '';
            }, $clean) ?? $clean;

            return trim($clean);
        }

        /**
         * Renders question text safely as rich HTML if it contains CKEditor markup,
         * or falls back to escaped newline-to-br rendering for plain-text Excel questions.
         */
        function renderQuestionHtml(string $text): string
        {
            $text = trim($text);
            if ($text === '') {
                return '';
            }

            if ($text !== strip_tags($text)) {
                return '<div class="question-html-content">' . sanitizeQuestionHtml($text) . '</div>';
            }

            return nl2br(h($text));
        }

        /**
         * Prepares question content for initializing inside CKEditor.
         */
        function formatQuestionForEditor(string $text): string
        {
            $text = trim($text);
            if ($text === '') {
                return '';
            }

            if ($text !== strip_tags($text)) {
                return sanitizeQuestionHtml($text);
            }

            $lines = preg_split('/\R/u', $text) ?: [$text];
            $paras = array_map(fn($line) => '<p>' . h($line) . '</p>', $lines);
            return implode('', $paras);
        }

        /**
         * Creates a new Question Bank Spreadsheet initialized with the exact header
         * structure and styling from 000_NEW_QB_TEMPLATE.xlsx.
         */
        function createTemplateSpreadsheet(): Spreadsheet
        {
            $templatePath = __DIR__ . '/000_NEW_QB_TEMPLATE.xlsx';
            if (file_exists($templatePath) && is_readable($templatePath)) {
                try {
                    return IOFactory::load($templatePath);
                } catch (Throwable $e) {
                    // Fall back to programmatic template creation below
                }
            }

            $spreadsheet = new Spreadsheet();
            $sheet       = $spreadsheet->getActiveSheet();
            $sheet->setTitle('Sheet1');

            $headers = [
                'A1' => 'Qno',
                'B1' => 'Chapter',
                'C1' => 'Category',
                'D1' => 'Marks',
                'E1' => 'Difficulty',
                'F1' => 'Question_Text',
                'G1' => 'Option_A',
                'H1' => 'Option_B',
                'I1' => 'Option_C',
                'J1' => 'Option_D',
                'K1' => 'Correct_Option',
                'L1' => 'Answer_Text',
            ];

            foreach ($headers as $cell => $text) {
                $sheet->setCellValue($cell, $text);
            }

            $sheet->getStyle('A1:L1')->applyFromArray([
                'font' => [
                    'name'  => 'Arial',
                    'size'  => 10,
                    'bold'  => true,
                    'color' => ['argb' => 'FFFFFFFF'],
                ],
                'fill' => [
                    'fillType'   => Fill::FILL_SOLID,
                    'startColor' => ['argb' => 'FF1F3864'],
                ],
            ]);

            return $spreadsheet;
        }

        /**
         * Robustly finds the "Questions" sheet regardless of case.
         */
        function getQuestionsSheet($spreadsheet)
        {
            $sheet = $spreadsheet->getSheetByName('Questions');
            if ($sheet !== null) {
                return $sheet;
            }
            foreach ($spreadsheet->getSheetNames() as $sheetName) {
                if (strtolower(trim($sheetName)) === 'questions') {
                    return $spreadsheet->getSheetByName($sheetName);
                }
            }
            return $spreadsheet->getActiveSheet();
        }

        /**
         * Dynamically maps column names to standard keys.
         */
        function detectColumnMap(array $data): array
        {
            $map       = [];
            $headerRow = 1;
            for ($i = 1; $i <= 5; $i++) {
                if (! isset($data[$i])) {
                    continue;
                }

                $tempMap = [];
                foreach ($data[$i] as $colLetter => $val) {
                    $cleanVal = strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $val));
                    if ($cleanVal === '') {
                        continue;
                    }

                    if (in_array($cleanVal, ['chaptername', 'chapter', 'chapterid', 'lessonpoem'])) {
                        $tempMap['Chapter'] = $colLetter;
                    } elseif (in_array($cleanVal, ['qno', 'questionno', 'questionnumber'])) {
                        $tempMap['QNo'] = $colLetter;
                    } elseif ($cleanVal === 'category') {
                        $tempMap['Category'] = $colLetter;
                    } elseif (in_array($cleanVal, ['questiontype', 'type'])) {
                        if (! isset($tempMap['Category'])) {
                    $tempMap['Category'] = $colLetter;
                        }
                    } elseif (in_array($cleanVal, ['marks', 'mark', 'weightage'])) {
                        $tempMap['Marks'] = $colLetter;
                    } elseif (in_array($cleanVal, ['difficulty', 'difficultylevel'])) {
                        $tempMap['Difficulty'] = $colLetter;
                    } elseif (in_array($cleanVal, ['questiontext', 'question', 'qtext'])) {
                        $tempMap['Question'] = $colLetter;
                    } elseif (in_array($cleanVal, ['optiona', 'mcqoptiona'])) {
                        $tempMap['OptionA'] = $colLetter;
                    } elseif (in_array($cleanVal, ['optionb', 'mcqoptionb'])) {
                        $tempMap['OptionB'] = $colLetter;
                    } elseif (in_array($cleanVal, ['optionc', 'mcqoptionc'])) {
                        $tempMap['OptionC'] = $colLetter;
                    } elseif (in_array($cleanVal, ['optiond', 'mcqoptiond'])) {
                        $tempMap['OptionD'] = $colLetter;
                    } elseif ($cleanVal === 'correctoption') {
                        $tempMap['CorrectOption'] = $colLetter;
                        if (! isset($tempMap['Answer'])) {
                    $tempMap['Answer'] = $colLetter;
                        }
                    } elseif (in_array($cleanVal, ['answer', 'answertext', 'answerkey', 'answerkeyanswer', 'answerkeymodelanswer', 'answermodelanswer'])) {
                        $tempMap['Answer']     = $colLetter;
                        $tempMap['AnswerText'] = $colLetter;
                    }

                }

                if (isset($tempMap['Question']) && (isset($tempMap['Chapter']) || isset($tempMap['QNo']))) {
                    $map       = $tempMap;
                    $headerRow = $i;
                    break;
                }
            }
            return ['map' => $map, 'row' => $headerRow];
        }

        function getQuestionBanks(string $folder): array
        {
            $files = glob($folder . '/*.xlsx') ?: [];
            $banks = array_map('basename', $files);
            sort($banks, SORT_NATURAL | SORT_FLAG_CASE);
            return $banks;
        }

        /**
         * Collects saved JSON question papers for the Load / Manage Saved Papers dropdown.
         */
        function collectSavedPapers(string $folder, string $ownerFolderKey): array
        {
            $savedPapersList   = [];
            $existingFileNames = [];
            if (! is_dir($folder)) {
                return [$savedPapersList, $existingFileNames];
            }

            // New QPs are stored directly in the user's folder. Also read legacy
            // date-based subfolders so previously saved papers remain available.
            $files = array_merge(
                glob($folder . '/*.json') ?: [],
                glob($folder . '/*/*.json') ?: []
            );
            $files = array_values(array_unique($files));
            usort($files, function ($a, $b) {return filemtime($b) <=> filemtime($a);});

            $safeOwnerKey = safeFolderKey($ownerFolderKey);
            foreach ($files as $file) {
                $relativeName = (dirname($file) === $folder)
                    ? basename($file)
                    : basename(dirname($file)) . '/' . basename($file);
                $relPath      = 'saved_papers/' . $safeOwnerKey . '/' . $relativeName;
                $fileNameOnly = pathinfo($file, PATHINFO_FILENAME);
                $savedPapersList[] = [
                    'path'  => $relPath,
                    'label' => $fileNameOnly,
                ];
                $folderName                       = basename(dirname($file));
                $existingFileNames[$folderName][] = strtolower($fileNameOnly);
            }

            return [$savedPapersList, $existingFileNames];
        }

        function formatQuestionBankLoadError(string $baseMessage, Throwable $e, string $bankName = ''): string
        {
            $label = $bankName !== '' ? ' (' . $bankName . ')' : '';
            error_log('Question bank load failed' . $label . ': ' . $e->getMessage());

            if (! class_exists('ZipArchive')) {
                return $baseMessage . ' PHP "zip" extension (ZipArchive) is not enabled in php.ini. Enable extension=zip and restart Apache.';
            }

            return $baseMessage;
        }

        function buildAutocompleteRows(array $questions): array
        {
            $rows = [];
            foreach ($questions as $aq) {
                $rows[] = [
                    'Chapter'    => trim((string) ($aq['Chapter'] ?? '')),
                    'Category'   => trim((string) ($aq['Category'] ?? '')),
                    'Marks'      => trim((string) ($aq['Marks'] ?? '')),
                    'Difficulty' => trim((string) ($aq['Difficulty'] ?? '')),
                ];
            }
            return $rows;
        }

        function normalizeQbCacheKey(string $path): string
        {
            clearstatcache(true, $path);
            $real = realpath($path);
            $norm = str_replace('\\', '/', $real !== false ? $real : $path);
            return DIRECTORY_SEPARATOR === '\\' ? strtolower($norm) : $norm;
        }

        function getQbSqlitePdo(): ?PDO
        {
            static $pdo = null;
            static $failed = false;
            if ($failed) {
                return null;
            }
            if ($pdo instanceof PDO) {
                return $pdo;
            }
            if (! class_exists('PDO') || ! extension_loaded('pdo_sqlite')) {
                $failed = true;
                return null;
            }

            global $dataRoot;
            $dbPath = $dataRoot . '/qb.sqlite';
            try {
                $pdo = new PDO('sqlite:' . $dbPath, null, null, [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                ]);
                $pdo->exec('PRAGMA journal_mode = WAL');
                $pdo->exec('PRAGMA synchronous = NORMAL');
                $pdo->exec('PRAGMA foreign_keys = ON');
                $pdo->exec('PRAGMA busy_timeout = 5000');
                $pdo->exec(
                    'CREATE TABLE IF NOT EXISTS cached_banks (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        file_path TEXT NOT NULL UNIQUE,
                        file_mtime INTEGER NOT NULL,
                        file_size INTEGER NOT NULL,
                        col_map_json TEXT NOT NULL,
                        synced_at TEXT NOT NULL
                    )'
                );
                $pdo->exec(
                    'CREATE TABLE IF NOT EXISTS cached_questions (
                        bank_id INTEGER NOT NULL,
                        q_index INTEGER NOT NULL,
                        excel_row INTEGER NOT NULL,
                        qno TEXT NOT NULL DEFAULT "",
                        chapter TEXT NOT NULL DEFAULT "",
                        category TEXT NOT NULL DEFAULT "",
                        marks TEXT NOT NULL DEFAULT "",
                        difficulty TEXT NOT NULL DEFAULT "",
                        question_html TEXT NOT NULL DEFAULT "",
                        option_a TEXT NOT NULL DEFAULT "",
                        option_b TEXT NOT NULL DEFAULT "",
                        option_c TEXT NOT NULL DEFAULT "",
                        option_d TEXT NOT NULL DEFAULT "",
                        correct_option TEXT NOT NULL DEFAULT "",
                        answer_text TEXT NOT NULL DEFAULT "",
                        answer_val TEXT NOT NULL DEFAULT "",
                        col_map_json TEXT NOT NULL DEFAULT "{}",
                        PRIMARY KEY (bank_id, q_index),
                        FOREIGN KEY (bank_id) REFERENCES cached_banks(id) ON DELETE CASCADE
                    )'
                );
                $pdo->exec('CREATE INDEX IF NOT EXISTS idx_cq_bank_row ON cached_questions(bank_id, excel_row)');
                $pdo->exec('CREATE INDEX IF NOT EXISTS idx_cq_filters ON cached_questions(bank_id, category, marks, chapter, difficulty)');
                return $pdo;
            } catch (Throwable $e) {
                error_log('SQLite QB cache unavailable: ' . $e->getMessage());
                $pdo    = null;
                $failed = true;
                return null;
            }
        }

        function loadQuestionBankFromXlsx(string $path): array
        {
            if (! class_exists('ZipArchive')) {
                throw new RuntimeException('PHP zip extension (ZipArchive) is not enabled.');
            }
            $questions   = [];
            $spreadsheet = IOFactory::load($path);
            $sheet       = getQuestionsSheet($spreadsheet);
            $data        = $sheet->toArray(null, true, true, true);

            $detect    = detectColumnMap($data);
            $colMap    = $detect['map'];
            $headerRow = $detect['row'];

            if (empty($colMap)) {
                $colMap = [
                    'QNo'           => 'A',
                    'Chapter'       => 'B',
                    'Category'      => 'C',
                    'Marks'         => 'D',
                    'Difficulty'    => 'E',
                    'Question'      => 'F',
                    'OptionA'       => 'G',
                    'OptionB'       => 'H',
                    'OptionC'       => 'I',
                    'OptionD'       => 'J',
                    'CorrectOption' => 'K',
                    'Answer'        => 'L',
                    'AnswerText'    => 'L',
                ];
            }

            for ($i = 1; $i <= $headerRow; $i++) {
                unset($data[$i]);
            }

            foreach ($data as $rowNumber => $row) {
                $qText = trim((string) ($row[$colMap['Question'] ?? 'F'] ?? ''));
                if (trim(strip_tags($qText)) === '') {
                    continue;
                }

                $answerVal        = trim((string) ($row[$colMap['Answer'] ?? 'L'] ?? ''));
                $correctOptionVal = isset($colMap['CorrectOption'])
                    ? trim((string) ($row[$colMap['CorrectOption']] ?? ''))
                    : '';
                $answerTextVal = isset($colMap['AnswerText'])
                    ? trim((string) ($row[$colMap['AnswerText']] ?? ''))
                    : $answerVal;
                if ($answerVal === '' && $correctOptionVal !== '') {
                    $answerVal = $correctOptionVal;
                }

                $questions[] = [
                    'Chapter'       => trim((string) ($row[$colMap['Chapter'] ?? 'B'] ?? '')),
                    'QNo'           => trim((string) ($row[$colMap['QNo'] ?? 'A'] ?? '')),
                    'Category'      => trim((string) ($row[$colMap['Category'] ?? 'C'] ?? '')),
                    'Marks'         => trim((string) ($row[$colMap['Marks'] ?? 'D'] ?? '')),
                    'Difficulty'    => trim((string) ($row[$colMap['Difficulty'] ?? 'E'] ?? '')),
                    'Question'      => $qText,
                    'OptionA'       => trim((string) ($row[$colMap['OptionA'] ?? 'G'] ?? '')),
                    'OptionB'       => trim((string) ($row[$colMap['OptionB'] ?? 'H'] ?? '')),
                    'OptionC'       => trim((string) ($row[$colMap['OptionC'] ?? 'I'] ?? '')),
                    'OptionD'       => trim((string) ($row[$colMap['OptionD'] ?? 'J'] ?? '')),
                    'CorrectOption' => $correctOptionVal !== '' ? $correctOptionVal : $answerVal,
                    'AnswerText'    => $answerTextVal,
                    'Answer'        => $answerVal,
                    '_ExcelRow'     => $rowNumber,
                    '_ColMap'       => $colMap,
                ];
            }
            return $questions;
        }

        function syncQuestionBankToSqlite(string $path, ?array $preloadedQuestions = null): array
        {
            $questions = $preloadedQuestions !== null ? array_values($preloadedQuestions) : loadQuestionBankFromXlsx($path);
            $pdo       = getQbSqlitePdo();
            if (! $pdo) {
                return $questions;
            }

            try {
                $cacheKey   = normalizeQbCacheKey($path);
                $mtime      = (int) @filemtime($path);
                $size       = (int) @filesize($path);
                $defaultMap = isset($questions[0]['_ColMap']) ? json_encode($questions[0]['_ColMap']) : '{}';

                $pdo->beginTransaction();

                $stmt = $pdo->prepare('SELECT id FROM cached_banks WHERE file_path = ?');
                $stmt->execute([$cacheKey]);
                $bankId = $stmt->fetchColumn();

                if ($bankId !== false) {
                    $bankId = (int) $bankId;
                    $pdo->prepare('UPDATE cached_banks SET file_mtime = ?, file_size = ?, col_map_json = ?, synced_at = ? WHERE id = ?')
                        ->execute([$mtime, $size, $defaultMap, date('Y-m-d H:i:s'), $bankId]);
                    $pdo->prepare('DELETE FROM cached_questions WHERE bank_id = ?')->execute([$bankId]);
                } else {
                    $pdo->prepare('INSERT INTO cached_banks (file_path, file_mtime, file_size, col_map_json, synced_at) VALUES (?, ?, ?, ?, ?)')
                        ->execute([$cacheKey, $mtime, $size, $defaultMap, date('Y-m-d H:i:s')]);
                    $bankId = (int) $pdo->lastInsertId();
                }

                $insertStmt = $pdo->prepare(
                    'INSERT INTO cached_questions (
                        bank_id, q_index, excel_row, qno, chapter, category, marks, difficulty,
                        question_html, option_a, option_b, option_c, option_d,
                        correct_option, answer_text, answer_val, col_map_json
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );

                foreach ($questions as $idx => $q) {
                    $colMapJson = isset($q['_ColMap']) ? json_encode($q['_ColMap']) : $defaultMap;
                    $insertStmt->execute([
                        $bankId,
                        (int) $idx,
                        (int) ($q['_ExcelRow'] ?? 0),
                        (string) ($q['QNo'] ?? ''),
                        (string) ($q['Chapter'] ?? ''),
                        (string) ($q['Category'] ?? ''),
                        (string) ($q['Marks'] ?? ''),
                        (string) ($q['Difficulty'] ?? ''),
                        (string) ($q['Question'] ?? ''),
                        (string) ($q['OptionA'] ?? ''),
                        (string) ($q['OptionB'] ?? ''),
                        (string) ($q['OptionC'] ?? ''),
                        (string) ($q['OptionD'] ?? ''),
                        (string) ($q['CorrectOption'] ?? ''),
                        (string) ($q['AnswerText'] ?? ''),
                        (string) ($q['Answer'] ?? ''),
                        $colMapJson,
                    ]);
                }

                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('SQLite QB sync failed (' . basename($path) . '): ' . $e->getMessage());
            }

            return $questions;
        }

        function updateCachedQuestionInSqlite(string $path, int $qIndex, array $q): void
        {
            $pdo = getQbSqlitePdo();
            if (! $pdo) {
                return;
            }
            try {
                $cacheKey = normalizeQbCacheKey($path);
                $mtime    = (int) @filemtime($path);
                $size     = (int) @filesize($path);

                $stmt = $pdo->prepare('SELECT id FROM cached_banks WHERE file_path = ?');
                $stmt->execute([$cacheKey]);
                $bankId = $stmt->fetchColumn();
                if ($bankId === false) {
                    syncQuestionBankToSqlite($path);
                    return;
                }
                $bankId = (int) $bankId;

                $colMapJson = isset($q['_ColMap']) ? json_encode($q['_ColMap']) : '{}';
                $pdo->beginTransaction();
                $pdo->prepare(
                    'INSERT INTO cached_questions (
                        bank_id, q_index, excel_row, qno, chapter, category, marks, difficulty,
                        question_html, option_a, option_b, option_c, option_d,
                        correct_option, answer_text, answer_val, col_map_json
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ON CONFLICT(bank_id, q_index) DO UPDATE SET
                        excel_row = excluded.excel_row,
                        qno = excluded.qno,
                        chapter = excluded.chapter,
                        category = excluded.category,
                        marks = excluded.marks,
                        difficulty = excluded.difficulty,
                        question_html = excluded.question_html,
                        option_a = excluded.option_a,
                        option_b = excluded.option_b,
                        option_c = excluded.option_c,
                        option_d = excluded.option_d,
                        correct_option = excluded.correct_option,
                        answer_text = excluded.answer_text,
                        answer_val = excluded.answer_val,
                        col_map_json = excluded.col_map_json'
                )->execute([
                    $bankId,
                    $qIndex,
                    (int) ($q['_ExcelRow'] ?? 0),
                    (string) ($q['QNo'] ?? ''),
                    (string) ($q['Chapter'] ?? ''),
                    (string) ($q['Category'] ?? ''),
                    (string) ($q['Marks'] ?? ''),
                    (string) ($q['Difficulty'] ?? ''),
                    (string) ($q['Question'] ?? ''),
                    (string) ($q['OptionA'] ?? ''),
                    (string) ($q['OptionB'] ?? ''),
                    (string) ($q['OptionC'] ?? ''),
                    (string) ($q['OptionD'] ?? ''),
                    (string) ($q['CorrectOption'] ?? ''),
                    (string) ($q['AnswerText'] ?? ''),
                    (string) ($q['Answer'] ?? ''),
                    $colMapJson,
                ]);
                $pdo->prepare('UPDATE cached_banks SET file_mtime = ?, file_size = ?, synced_at = ? WHERE id = ?')
                    ->execute([$mtime, $size, date('Y-m-d H:i:s'), $bankId]);
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('SQLite QB row update failed (' . basename($path) . '): ' . $e->getMessage());
            }
        }

        function deleteCachedBankFromSqlite(string $path): void
        {
            $pdo = getQbSqlitePdo();
            if (! $pdo) {
                return;
            }
            try {
                $norm = str_replace('\\', '/', $path);
                $key1 = DIRECTORY_SEPARATOR === '\\' ? strtolower($norm) : $norm;
                $key2 = normalizeQbCacheKey($path);
                $stmt = $pdo->prepare('DELETE FROM cached_banks WHERE file_path = ? OR file_path = ?');
                $stmt->execute([$key1, $key2]);
            } catch (Throwable $e) {
                error_log('SQLite QB cache delete failed: ' . $e->getMessage());
            }
        }

        function loadQuestionBank(string $path): array
        {
            if (! class_exists('ZipArchive')) {
                throw new RuntimeException('PHP zip extension (ZipArchive) is not enabled.');
            }
            clearstatcache(true, $path);
            if (! is_file($path) || ! is_readable($path)) {
                return loadQuestionBankFromXlsx($path);
            }

            $pdo = getQbSqlitePdo();
            if (! $pdo) {
                return loadQuestionBankFromXlsx($path);
            }

            try {
                $cacheKey = normalizeQbCacheKey($path);
                $mtime    = (int) @filemtime($path);
                $size     = (int) @filesize($path);

                $stmt = $pdo->prepare('SELECT id, file_mtime, file_size, col_map_json FROM cached_banks WHERE file_path = ?');
                $stmt->execute([$cacheKey]);
                $bankRow = $stmt->fetch();

                if ($bankRow && (int) $bankRow['file_mtime'] === $mtime && (int) $bankRow['file_size'] === $size) {
                    $qStmt = $pdo->prepare(
                        'SELECT q_index, excel_row, qno, chapter, category, marks, difficulty,
                                question_html, option_a, option_b, option_c, option_d,
                                correct_option, answer_text, answer_val, col_map_json
                         FROM cached_questions
                         WHERE bank_id = ?
                         ORDER BY q_index ASC'
                    );
                    $qStmt->execute([(int) $bankRow['id']]);
                    $rows = $qStmt->fetchAll();

                    $lastMapJson = (string) ($bankRow['col_map_json'] ?? '{}');
                    $decodedMap  = json_decode($lastMapJson, true);
                    if (! is_array($decodedMap)) {
                        $decodedMap = [];
                    }

                    $questions = [];
                    foreach ($rows as $row) {
                        $rowMapJson = (string) ($row['col_map_json'] ?? '{}');
                        if ($rowMapJson !== $lastMapJson) {
                            $lastMapJson = $rowMapJson;
                            $tmpMap      = json_decode($rowMapJson, true);
                            $decodedMap  = is_array($tmpMap) ? $tmpMap : [];
                        }
                        $questions[(int) $row['q_index']] = [
                            'Chapter'       => (string) $row['chapter'],
                            'QNo'           => (string) $row['qno'],
                            'Category'      => (string) $row['category'],
                            'Marks'         => (string) $row['marks'],
                            'Difficulty'    => (string) $row['difficulty'],
                            'Question'      => (string) $row['question_html'],
                            'OptionA'       => (string) $row['option_a'],
                            'OptionB'       => (string) $row['option_b'],
                            'OptionC'       => (string) $row['option_c'],
                            'OptionD'       => (string) $row['option_d'],
                            'CorrectOption' => (string) $row['correct_option'],
                            'AnswerText'    => (string) $row['answer_text'],
                            'Answer'        => (string) $row['answer_val'],
                            '_ExcelRow'     => (int) $row['excel_row'],
                            '_ColMap'       => $decodedMap,
                        ];
                    }
                    return $questions;
                }
            } catch (Throwable $e) {
                error_log('SQLite QB cache read failed (' . basename($path) . '): ' . $e->getMessage());
                return loadQuestionBankFromXlsx($path);
            }

            return syncQuestionBankToSqlite($path);
        }

        function csrfToken(): string
        {
            if (empty($_SESSION['csrf'])) {
                $_SESSION['csrf'] = bin2hex(random_bytes(32));
            }
            return $_SESSION['csrf'];
        }

        function verifyCsrf(): void
        {
            if (
                ! isset($_POST['csrf']) ||
                ! hash_equals($_SESSION['csrf'] ?? '', (string) $_POST['csrf'])
            ) {
                http_response_code(403);
                exit('Invalid request token.');
            }
        }

        function matchesFilters(array $q, string $category, string $marks, string $chapter, string $difficulty, string $search): bool
        {
            $matchFilters =
                ($category === 'All' || $q['Category'] === $category) &&
                ($marks === 'All' || (string) $q['Marks'] === (string) $marks) &&
                ($chapter === 'All' || $q['Chapter'] === $chapter) &&
                ($difficulty === 'All' || $q['Difficulty'] === $difficulty);

            if (! $matchFilters) {
                return false;
            }

            if ($search !== '') {
                $searchLower     = strtolower($search);
                $plainQuestion   = html_entity_decode(strip_tags((string) $q['Question']), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $contentToSearch = strtolower($q['QNo'] . ' ' . $plainQuestion . ' ' . $q['Chapter'] . ' ' . $q['Category'] . ' ' . $q['OptionA'] . ' ' . $q['OptionB'] . ' ' . $q['OptionC'] . ' ' . $q['OptionD']);

                if (strpos($contentToSearch, $searchLower) === false) {
                    return false;
                }
            }

            return true;
        }

        function cleanWordText(string $text): string
        {
            $text = str_replace("\r", "", $text);
            return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text) ?? '';
        }

        function normalizeQuestionHtmlForWord(string $html): string
        {
            $html = preg_replace_callback('/<table\b[^>]*>/i', function ($match) {
                $tableTag = $match[0];
                if (preg_match('/\bborder\s*=/i', $tableTag)) {
                    return $tableTag;
                }

                if (preg_match('/\bstyle\s*=\s*(["\'])(.*?)\1/is', $tableTag, $styleMatch)) {
                    if (preg_match('/\bborder(?:-(?:top|right|bottom|left))?(?:-(?:width|style|color))?\s*:/i', $styleMatch[2])) {
                        return $tableTag;
                    }

                    $style = rtrim(trim($styleMatch[2]), ';') . ';border:1px #000000 solid';
                    return str_replace($styleMatch[0], 'style=' . $styleMatch[1] . $style . $styleMatch[1], $tableTag);
                }

                return rtrim(substr($tableTag, 0, -1)) . ' style="border:1px #000000 solid">';
            }, $html) ?? $html;

            return preg_replace_callback('/<(br|img)\b[^>]*>/i', function ($match) {
                if (preg_match('/\/\s*>$/', $match[0])) {
                    return $match[0];
                }

                return rtrim(substr($match[0], 0, -1)) . ' />';
            }, $html) ?? $html;
        }

        /**
         * Appends inline-formatted HTML or plain text to a PhpWord TextRun.
         */
        function addFormattedLineToWordRun($qRun, string $htmlLine): void
        {
            $tokens = preg_split('/(<\/?(?:b|strong|i|em|u|s|sub|sup)\b[^>]*>)/i', $htmlLine, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
            if (! $tokens) {
                return;
            }

            $bold      = false;
            $italic    = false;
            $underline = false;
            $strike    = false;
            $sub       = false;
            $sup       = false;

            foreach ($tokens as $tok) {
                if (preg_match('/^<(\/?)(b|strong|i|em|u|s|sub|sup)\b[^>]*>$/i', $tok, $m)) {
                    $isClosing = ($m[1] === '/');
                    $tag       = strtolower($m[2]);
                    if ($tag === 'b' || $tag === 'strong') {
                        $bold = ! $isClosing;
                    } elseif ($tag === 'i' || $tag === 'em') {
                        $italic = ! $isClosing;
                    } elseif ($tag === 'u') {
                        $underline = ! $isClosing;
                    } elseif ($tag === 's') {
                        $strike = ! $isClosing;
                    } elseif ($tag === 'sub') {
                        $sub = ! $isClosing;
                        if ($sub) {
                    $sup = false;
                        }
                    } elseif ($tag === 'sup') {
                        $sup = ! $isClosing;
                        if ($sup) {
                    $sub = false;
                        }
                    }
                } else {
                    $plain = html_entity_decode(strip_tags($tok), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    $plain = cleanWordText($plain);
                    if ($plain === '') {
                        continue;
                    }

                    $style = ['size' => 10];
                    if ($bold) {
                        $style['bold'] = true;
                    }
                    if ($italic) {
                        $style['italic'] = true;
                    }
                    if ($underline) {
                        $style['underline'] = 'single';
                    }
                    if ($strike) {
                        $style['strikethrough'] = true;
                    }
                    if ($sub) {
                        $style['subScript'] = true;
                    } elseif ($sup) {
                        $style['superScript'] = true;
                    }

                    $qRun->addText($plain, $style);
                }
            }
        }

        function addQuestionToWord(PhpWord $word, array $q, int $number): void
        {
            $section     = $word->getSections()[0];
            $rawQuestion = trim((string) ($q['Question'] ?? ''));

            // Let PhpWord's HTML renderer consume CKEditor HTML instead of flattening
            // it to plain text. This preserves bold/italic/underline, sub/superscript,
            // lists, block paragraphs, tables and embedded equation images.
            if ($rawQuestion !== '' && $rawQuestion !== strip_tags($rawQuestion)) {
                $safeHtml     = sanitizeQuestionHtml($rawQuestion);
                $numberMarkup = '<span style="font-weight:normal">' . h($number . '.') . '</span>&nbsp;';
                if (preg_match('/^\s*<p\b/i', $safeHtml)) {
                    $questionHtml = preg_replace('/(<p\b[^>]*>)/i', '$1' . $numberMarkup, $safeHtml, 1) ?? $safeHtml;
                } else {
                    $questionHtml = '<p style="margin-left:36pt; margin-bottom:0pt; line-height:100%;">'
                        . $numberMarkup . '</p>' . $safeHtml;
                }
                $questionHtml = normalizeQuestionHtmlForWord($questionHtml);

                try {
                    $elementCount = count($section->getElements());
                    WordHtml::addHtml($section, $questionHtml, false, false);
                    $isFirstTextRun = true;
                    foreach (array_slice($section->getElements(), $elementCount) as $element) {
                        if ($element instanceof WordTextRun) {
                            $paragraphStyle = $element->getParagraphStyle();
                            if ($paragraphStyle instanceof WordParagraph) {
                                $paragraphStyle->setIndentation(
                                    $isFirstTextRun
                                        ? ['left' => 480, 'hanging' => 480]
                                        : ['left' => 480]
                                );
                                $paragraphStyle->setSpaceAfter(max(60, (int) $paragraphStyle->getSpaceAfter()));
                                $isFirstTextRun = false;
                            }
                        } elseif ($element instanceof WordTable) {
                            $tableStyle = $element->getStyle();
                            if ($tableStyle instanceof WordTableStyle) {
                                $tableStyle->setIndent(new TblWidth(480, 'dxa'));
                                $tableStyle->setCellMarginTop(60);
                                $tableStyle->setCellMarginBottom(60);
                                $tableStyle->setCellMarginLeft(100);
                                $tableStyle->setCellMarginRight(100);
                            }
                        }
                    }
                } catch (Throwable $e) {
                    // Fallback for unusual HTML that PhpWord cannot parse.
                    $plain = html_entity_decode(strip_tags($safeHtml), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    $section->addText(
                        $number . '. ' . cleanWordText($plain),
                        ['size' => 10],
                        ['spaceBefore' => 0, 'spaceAfter' => 0, 'lineHeight' => 1.0]
                    );
                }
            } else {
                $section->addText(
                    $number . '. ' . cleanWordText($rawQuestion),
                    ['size' => 10],
                    ['spaceBefore' => 0, 'spaceAfter' => 0, 'lineHeight' => 1.0,
                        'indentation'  => ['left' => 480, 'hanging' => 480]]
                );
            }

            $options = [
                trim(cleanWordText((string) ($q['OptionA'] ?? ''))),
                trim(cleanWordText((string) ($q['OptionB'] ?? ''))),
                trim(cleanWordText((string) ($q['OptionC'] ?? ''))),
                trim(cleanWordText((string) ($q['OptionD'] ?? ''))),
            ];
            $hasOptions = implode('', $options) !== '';

            if ($hasOptions) {
                $maxLen = max(array_map(function ($v) {
                    return function_exists('mb_strlen') ? mb_strlen($v, 'UTF-8') : strlen($v);
                }, $options));

                $optionTable = $section->addTable([
                    'borderSize'  => 0,
                    'borderColor' => 'FFFFFF',
                    'cellMargin'  => 0,
                    'cellSpacing' => 0,
                    'width'       => 100 * 50,
                    'unit'        => 'pct',
                    'indent'      => new TblWidth(480, 'dxa'),
                ]);

                $cellStyle = [
                    'borderSize'  => 0,
                    'borderColor' => 'FFFFFF',
                    'valign'      => 'top',
                ];
                $cellPara = [
                    'spaceBefore' => 0,
                    'spaceAfter'  => 0,
                    'lineHeight'  => 1.0,
                ];
                $font = ['size' => 9];

                if ($maxLen <= 22) {
                    $optionTable->addRow(null, ['cantSplit' => true]);
                    foreach ($options as $idx => $opt) {
                        $label = chr(65 + $idx);
                        $optionTable->addCell(2350, $cellStyle)->addText(
                    '(' . $label . ') ' . $opt,
                    $font,
                    $cellPara
                        );
                    }
                } else {
                    for ($row = 0; $row < 2; $row++) {
                        $optionTable->addRow(null, ['cantSplit' => true]);
                        for ($col = 0; $col < 2; $col++) {
                    $idx   = ($row * 2) + $col;
                    $label = chr(65 + $idx);
                    $optionTable->addCell(4700, $cellStyle)->addText(
                        '(' . $label . ') ' . $options[$idx],
                        $font,
                        $cellPara
                    );
                        }
                    }
                }
            }
        }

        function getSectionKey(array $q): string
        {
            $cat = trim($q['Category']);
            if ($cat === '') {
                $cat = 'Uncategorized';
            }

            $mks = (int) $q['Marks'];

            if (stripos($cat, 'long') !== false || preg_match('/\bla\b/i', $cat)) {
                return $cat . ' (' . $mks . ' Marks)';
            }
            return $cat;
        }

        function getCategorySortWeight(string $cat): int
        {
            $c = strtolower(trim($cat));
            if (strpos($c, 'mcq') !== false || strpos($c, 'multiple choice') !== false) {
                return 1;
            }

            if (strpos($c, 'very short') !== false || preg_match('/\bvsa\b/', $c)) {
                return 2;
            }

            if (strpos($c, 'short') !== false || preg_match('/\bsa\b/', $c)) {
                return 3;
            }

            if (strpos($c, 'long') !== false && strpos($c, '3') !== false) {
                return 4;
            }

            if (strpos($c, 'long') !== false && strpos($c, '4') !== false) {
                return 5;
            }

            if (strpos($c, 'long') !== false && strpos($c, '5') !== false) {
                return 6;
            }

            if (strpos($c, 'long') !== false || preg_match('/\bla\b/', $c)) {
                return 7;
            }

            return 99;
        }

        function getSectionOrder(string $secKey): int
        {
            $hash = md5($secKey);
            if (isset($_SESSION['section_order'][$hash]) && $_SESSION['section_order'][$hash] !== '') {
                return (int) $_SESSION['section_order'][$hash];
            }
            return getCategorySortWeight($secKey);
        }

        function getSectionHeading(string $secKey): string
        {
            $hash = md5($secKey);
            if (isset($_SESSION['section_heading'][$hash]) && trim($_SESSION['section_heading'][$hash]) !== '') {
                return trim($_SESSION['section_heading'][$hash]);
            }
            return strtoupper($secKey);
        }

        function sectionOrderRoman(int $index): string
        {
            $number = max(1, $index + 1);
            $map    = [
                1000 => 'M', 900 => 'CM', 500 => 'D', 400 => 'CD',
                100  => 'C', 90  => 'XC', 50  => 'L', 40  => 'XL',
                10   => 'X', 9   => 'IX', 5   => 'V', 4   => 'IV', 1 => 'I',
            ];
            $roman = '';
            foreach ($map as $value => $symbol) {
                while ($number >= $value) {
                    $roman  .= $symbol;
                    $number -= $value;
                }
            }
            return $roman;
        }

        /**
         * Build the marks summary shown beside each DOCX section heading.
         *
         * Uniform marks:
         *   (1M x 10 = 10)
         *
         * Mixed marks within one section:
         *   (1M x 5 = 5; 2M x 3 = 6; Total = 11)
         */
        function getSectionMarksSummary(array $groupQuestions): string
        {
            $byMarks    = [];
            $totalMarks = 0;

            foreach ($groupQuestions as $q) {
                $marks = (int) ($q['Marks'] ?? 0);
                if ($marks < 0) {
                    $marks = 0;
                }

                if (! isset($byMarks[$marks])) {
                    $byMarks[$marks] = 0;
                }
                $byMarks[$marks]++;
                $totalMarks += $marks;
            }

            if (empty($groupQuestions)) {
                return '(0M x 0 = 0)';
            }

            ksort($byMarks, SORT_NUMERIC);

            // The normal case: every question in the section carries the same marks.
            if (count($byMarks) === 1) {
                $marks = (int) array_key_first($byMarks);
                $count = $byMarks[$marks];
                return '(' . $marks . 'M x ' . $count . ' = ' . $totalMarks . ')';
            }

            // Mixed-mark sections: show each mark group and the section total.
            $parts = [];
            foreach ($byMarks as $marks => $count) {
                $subtotal = (int) $marks * (int) $count;
                $parts[]  = $marks . 'M x ' . $count . ' = ' . $subtotal;
            }

            return '(' . implode('; ', $parts) . '; Total = ' . $totalMarks . ')';
        }

        $csrf                       = csrfToken();
        $message     = '';
        $messageType = '';
        $flashTarget = '';
        if (! empty($_SESSION['flash_message'])) {
            $message     = (string) $_SESSION['flash_message'];
            $messageType = (string) ($_SESSION['flash_type'] ?? 'success');
            $flashTarget = (string) ($_SESSION['flash_target'] ?? '');
            unset($_SESSION['flash_message'], $_SESSION['flash_type'], $_SESSION['flash_target']);
        }
        $justAddedId                = null;
        $focusBasketId              = null;
        $editingBasketId            = null;
        $editId                     = null;
        $editBankId                 = null;
        $justEditedBankId           = null;
        $scrollToBasket             = false;
        $scrollToPreview            = false;
        $scrollToCreateQuestion     = false;
        $scrollToAvailableQuestions = false;
        $keepCreateQuestionOpen     = false;
        $resetFiltersOnBankSwitch   = false;

        $questionBanks = getQuestionBanks($bankFolder);

        // Default to blank ('') so "None" is selected initially. The value is checked
        // against the active owner's actual folder, so a teacher cannot request another
        // teacher's workbook by changing the URL.
        $previousBank = $_SESSION['selected_bank'] ?? '';
        if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['bank']) && ! isset($_GET['keep_basket'])) {
            $selectedBank = (string) $_GET['bank'];
        } else {
            $selectedBank = $_GET['bank'] ?? $previousBank;
        }

        if ($selectedBank !== '' && ! in_array($selectedBank, $questionBanks, true)) {
            $selectedBank = '';
        }

        /* Delete Question Bank */
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_bank'])) {
            verifyCsrf();
            if (! isAdmin()) {
                http_response_code(403);
                exit('Access denied.');
            }

            $deleteBankName = trim((string) ($_POST['delete_bank_name'] ?? ''));
            $deleteBankName = basename($deleteBankName);
            $deleteBankPath = $bankFolder . '/' . $deleteBankName;

            if ($deleteBankName === '' || strtolower(pathinfo($deleteBankName, PATHINFO_EXTENSION)) !== 'xlsx') {
                $message     = 'Please select a valid Question Bank to delete.';
                $messageType = 'error';
            } elseif (! in_array($deleteBankName, $questionBanks, true)) {
                $message     = 'The selected Question Bank could not be found.';
                $messageType = 'error';
            } else {
                try {
                    $realBankFolder = realpath($bankFolder);
                    $realBankPath   = file_exists($deleteBankPath) ? realpath($deleteBankPath) : false;

                    if (! $realBankFolder || ! $realBankPath || ! is_file($realBankPath)
                        || ! str_starts_with($realBankPath, $realBankFolder . DIRECTORY_SEPARATOR)) {
                        throw new RuntimeException('Invalid Question Bank path.');
                    }

                    // Move the Question Bank to this owner's private trash_bin instead of
                    // permanently deleting it. The original filename is preserved; if a file
                    // with the same name already exists in trash, add a timestamp suffix.
                    $trashBinFolder = $bankFolder . '/trash_bin';
                    if (! is_dir($trashBinFolder) && ! @mkdir($trashBinFolder, 0755, true)) {
                        throw new RuntimeException('The Question Bank trash_bin folder could not be created.');
                    }

                    $trashTarget = $trashBinFolder . '/' . basename($deleteBankName);
                    if (file_exists($trashTarget)) {
                        $baseName    = pathinfo($deleteBankName, PATHINFO_FILENAME);
                        $extension   = pathinfo($deleteBankName, PATHINFO_EXTENSION);
                        $trashTarget = $trashBinFolder . '/' . $baseName . '_trashed_' . date('Ymd_His') . '.' . $extension;

                        // Avoid an extremely unlikely same-second collision.
                        $suffix = 2;
                        while (file_exists($trashTarget)) {
                    $trashTarget = $trashBinFolder . '/' . $baseName . '_trashed_' . date('Ymd_His') . '_' . $suffix . '.' . $extension;
                    $suffix++;
                        }
                    }

                    if (! @rename($realBankPath, $trashTarget)) {
                        throw new RuntimeException('The Question Bank file could not be moved to the trash_bin.');
                    }
                    deleteCachedBankFromSqlite($realBankPath);

                    // Deleting the active Question Bank also clears all in-memory paper state
                    // because the basket questions belong to the deleted workbook.
                    if ((string) ($_SESSION['selected_bank'] ?? '') === $deleteBankName || $selectedBank === $deleteBankName) {
                        $_SESSION['selected_bank']     = '';
                        $_SESSION['basket']            = [];
                        $_SESSION['doc_config']        = [];
                        $_SESSION['section_order']     = [];
                        $_SESSION['section_heading']   = [];
                        $_SESSION['loaded_paper_path'] = '';
                        $_SESSION['creating_new_bank'] = false;
                        $selectedBank                  = '';
                    }

                    $questionBanks = getQuestionBanks($bankFolder);
                    $message       = 'Question Bank "' . $deleteBankName . '" was moved to the trash_bin successfully.';
                    $messageType   = 'success';
                } catch (Throwable $e) {
                    $message     = 'Could not delete the Question Bank. Please ensure the file and data folder are writable.';
                    $messageType = 'error';
                }
            }
        }

        // When switching to a different Question Bank via GET, clear basket and paper settings
        if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['bank']) && ! isset($_GET['keep_basket']) && ($selectedBank !== $previousBank || ! empty($_SESSION['creating_new_bank']))) {
            $_SESSION['basket']            = [];
            $_SESSION['doc_config']        = [];
            $_SESSION['section_order']     = [];
            $_SESSION['section_heading']   = [];
            $_SESSION['loaded_paper_path'] = '';
            $_SESSION['creating_new_bank'] = false;
        }

        // Trigger focus/scroll to Available Questions when a Question Bank is loaded via GET
        if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['bank']) && $selectedBank !== '') {
            $scrollToAvailableQuestions = true;
        }

        $_SESSION['selected_bank'] = $selectedBank;

        $questions = [];
        if ($selectedBank !== '') {
            try {
                $questions = loadQuestionBank($bankFolder . '/' . basename($selectedBank));
            } catch (Throwable $e) {
                $message     = formatQuestionBankLoadError('Could not load the selected question bank.', $e, $selectedBank);
                $messageType = 'error';
            }
        }

        // Values used by the Create & Add New Question autocomplete controls.
        // They are generated from the currently selected XLSX rows so suggestions
        // always reflect the actual data in that Question Bank.
        $newQuestionAutocompleteRows = buildAutocompleteRows($questions);

        if (! isset($_SESSION['basket'])) {
            $_SESSION['basket'] = [];
        }

        /* Fetch Saved JSON Papers */
        [$savedPapersList, $existingFileNames] = collectSavedPapers($savedPapersFolder, $activeOwner['folder_key']);
        $existingFileNamesJson                 = json_encode($existingFileNames);

        /* Change own password */
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['change_password'])) {
            verifyCsrf();

            $currentPassword = (string) ($_POST['current_password'] ?? '');
            $newPassword     = (string) ($_POST['new_password'] ?? '');
            $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

            if ($currentPassword === '' || $newPassword === '' || $confirmPassword === '') {
                $message     = 'Please fill in all password fields.';
                $messageType = 'error';
            } elseif (! password_verify($currentPassword, (string) ($loggedInUser['password_hash'] ?? ''))) {
                $message     = 'The current password is incorrect.';
                $messageType = 'error';
            } elseif (strlen($newPassword) < 6) {
                $message     = 'The new password must contain at least 6 characters.';
                $messageType = 'error';
            } elseif ($newPassword !== $confirmPassword) {
                $message     = 'The new password and confirmation do not match.';
                $messageType = 'error';
            } elseif (password_verify($newPassword, (string) ($loggedInUser['password_hash'] ?? ''))) {
                $message     = 'The new password must be different from the current password.';
                $messageType = 'error';
            } else {
                try {
                    $users   = loadUsers();
                    $updated = false;

                    foreach ($users as &$account) {
                        if ((int) ($account['id'] ?? 0) === (int) $loggedInUser['id']) {
                    $account['password_hash']       = password_hash($newPassword, PASSWORD_DEFAULT);
                    $account['password_changed_at'] = date('Y-m-d H:i:s');
                    $updated                        = true;
                    break;
                        }
                    }
                    unset($account);

                    if (! $updated) {
                        throw new RuntimeException('User account could not be found.');
                    }

                    saveUsers($users);

                    // Refresh the authenticated session and user record after a password change.
                    session_regenerate_id(true);
                    $freshUser = currentUser();
                    if ($freshUser) {
                        $_SESSION['is_authenticated'] = true;
                        $_SESSION['user_id']          = (int) $freshUser['id'];
                        $_SESSION['username']         = $freshUser['username'];
                        $_SESSION['display_name']     = $freshUser['display_name'];
                        $_SESSION['role']             = $freshUser['role'];
                        $_SESSION['subject']          = $freshUser['subject'];
                        $_SESSION['teacher_id']       = $freshUser['folder_key'];
                    }

                    $message     = 'Your password has been changed successfully.';
                    $messageType = 'success';
                } catch (Throwable $e) {
                    $message     = 'Could not change the password. Please ensure the data folder is writable.';
                    $messageType = 'error';
                }
            }
        }

        /* Import XLSX */
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['import_bank'])) {
            verifyCsrf();
            if (! isAdmin()) {
                http_response_code(403);
                exit('Access denied.');
            }

            if (! isset($_FILES['question_bank']) || $_FILES['question_bank']['error'] !== UPLOAD_ERR_OK) {
                $message     = 'Please select an XLSX file.';
                $messageType = 'error';
            } else {
                $originalName = $_FILES['question_bank']['name'];
                $extension    = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

                if ($extension !== 'xlsx') {
                    $message     = 'Only .xlsx files are allowed.';
                    $messageType = 'error';
                } else {
                    $safeName = preg_replace('/[^A-Za-z0-9._ -]/', '_', $originalName);
                    $target   = $bankFolder . '/' . $safeName;

                    try {
                        $spreadsheet = IOFactory::load($_FILES['question_bank']['tmp_name']);
                        $sheet       = getQuestionsSheet($spreadsheet);
                        $data        = $sheet->toArray(null, true, true, true);

                        $detect = detectColumnMap($data);

                        if (empty($detect['map']) || ! isset($detect['map']['Question'])) {
                    $message     = 'Invalid Excel format. We could not automatically detect a "Question" or "Question_Text" column in the first 5 rows.';
                    $messageType = 'error';
                        } elseif (file_exists($target)) {
                    $message     = 'That question bank already exists. Rename the XLSX and upload again.';
                    $messageType = 'error';
                        } elseif (move_uploaded_file($_FILES['question_bank']['tmp_name'], $target)) {
                    $_SESSION['selected_bank']     = $safeName;
                    $_SESSION['creating_new_bank'] = false;
                    $_SESSION['basket']            = [];
                    $_SESSION['doc_config']        = [];
                    $_SESSION['section_order']     = [];
                    $_SESSION['section_heading']   = [];
                    // Importing/loading a new Question Bank starts a new Question Paper context.
                    // Never carry the previously loaded QP save target into the new bank.
                    $_SESSION['loaded_paper_path'] = '';
                    $message                       = 'Question bank imported successfully. Columns auto-detected!';
                    $messageType                   = 'success';
                    header('Location: ' . basename($_SERVER['PHP_SELF']) . '?bank=' . urlencode($safeName));
                    exit;
                        }
                    } catch (Throwable $e) {
                        $message     = formatQuestionBankLoadError('Could not read the Excel file. Please check that it is a valid XLSX.', $e, $originalName ?? '');
                        $messageType = 'error';
                    }
                }
            }
        }

        /* Administrator: teacher account management */
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['admin_user_action'])) {
            verifyCsrf();
            if (! isAdmin()) {
                http_response_code(403);
                exit('Access denied.');
            }

            $adminAction = $_POST['admin_user_action'];
            try {
                $users = loadUsers();
                if ($adminAction === 'create_teacher') {
                    $username    = trim((string) ($_POST['new_username'] ?? ''));
                    $displayName = trim((string) ($_POST['new_display_name'] ?? ''));
                    $subject     = trim((string) ($_POST['new_subject'] ?? ''));
                    $password    = (string) ($_POST['new_password'] ?? '');
                    if ($username === '' || $displayName === '' || $subject === '' || $password === '') {
                        throw new RuntimeException('Username, display name, subject and password are required.');
                    }
                    if (strlen($password) < 6) {
                        throw new RuntimeException('Password must contain at least 6 characters.');
                    }
                    foreach ($users as $u) {
                        if (strcasecmp((string) $u['username'], $username) === 0) {
                    throw new RuntimeException('That username already exists.');
                        }
                    }
                    $baseFolder  = safeFolderKey($username);
                    $folderKey   = $baseFolder;
                    $n           = 2;
                    $usedFolders = array_map(fn($u) => (string) $u['folder_key'], $users);
                    while (in_array($folderKey, $usedFolders, true)
                        || is_dir($allQuestionBanksRoot . '/' . $folderKey)
                        || is_dir($allSavedPapersRoot . '/' . $folderKey)) {
                        $folderKey = $baseFolder . '_' . $n++;
                    }

                    $nextId  = empty($users) ? 1 : (max(array_map(fn($u) => (int) $u['id'], $users)) + 1);
                    $users[] = [
                        'id'            => $nextId,
                        'username'      => $username,
                        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                        'display_name'  => $displayName,
                        'subject'       => $subject,
                        'role'          => 'teacher',
                        'folder_key'    => $folderKey,
                        'active'        => 1,
                        'created_at'    => date('Y-m-d H:i:s'),
                    ];
                    saveUsers($users);
                    mkdir($allQuestionBanksRoot . '/' . $folderKey, 0755, true);
                    mkdir($allSavedPapersRoot . '/' . $folderKey, 0755, true);
                    $message     = 'Teacher account created successfully.';
                    $messageType = 'success';
                } elseif ($adminAction === 'edit_teacher') {
                    $teacherId   = (int) ($_POST['teacher_id'] ?? 0);
                    $username    = trim((string) ($_POST['edit_username'] ?? ''));
                    $displayName = trim((string) ($_POST['edit_display_name'] ?? ''));
                    $subject     = trim((string) ($_POST['edit_subject'] ?? ''));
                    $newPassword = (string) ($_POST['edit_password'] ?? '');

                    if ($teacherId <= 0 || $username === '' || $displayName === '' || $subject === '') {
                        throw new RuntimeException('Teacher name, username and subject are required.');
                    }
                    if (strlen($username) < 3) {
                        throw new RuntimeException('Username must contain at least 3 characters.');
                    }
                    if ($newPassword !== '' && strlen($newPassword) < 6) {
                        throw new RuntimeException('Password must contain at least 6 characters.');
                    }

                    $found = false;
                    foreach ($users as &$u) {
                        if ((int) $u['id'] === $teacherId && ($u['role'] ?? '') === 'teacher') {
                    foreach ($users as $other) {
                        if ((int) ($other['id'] ?? 0) !== $teacherId && strcasecmp((string) ($other['username'] ?? ''), $username) === 0) {
                            throw new RuntimeException('That username is already in use.');
                        }
                    }
                    $u['username']     = $username;
                    $u['display_name'] = $displayName;
                    $u['subject']      = $subject;
                    if ($newPassword !== '') {
                        $u['password_hash']       = password_hash($newPassword, PASSWORD_DEFAULT);
                        $u['password_changed_at'] = date('Y-m-d H:i:s');
                    }
                    $u['updated_at'] = date('Y-m-d H:i:s');
                    $found           = true;
                    break;
                        }
                    }
                    unset($u);
                    if (! $found) {
                        throw new RuntimeException('Teacher account not found.');
                    }

                    saveUsers($users);
                    $message     = 'Teacher account details updated successfully.';
                    $messageType = 'success';
                } elseif ($adminAction === 'toggle_teacher') {
                    $teacherId = (int) ($_POST['teacher_id'] ?? 0);
                    $found     = false;
                    foreach ($users as &$u) {
                        if ((int) $u['id'] === $teacherId && ($u['role'] ?? '') === 'teacher') {
                    $u['active'] = empty($u['active']) ? 1 : 0;
                    $found       = true;
                    break;
                        }
                    }
                    unset($u);
                    if (! $found) {
                        throw new RuntimeException('Teacher account not found.');
                    }

                    saveUsers($users);
                    $message     = 'Teacher account status updated.';
                    $messageType = 'success';
                } elseif ($adminAction === 'reset_password') {
                    $teacherId   = (int) ($_POST['teacher_id'] ?? 0);
                    $newPassword = (string) ($_POST['reset_password'] ?? '');
                    if (strlen($newPassword) < 6) {
                        throw new RuntimeException('New password must contain at least 6 characters.');
                    }

                    $found = false;
                    foreach ($users as &$u) {
                        if ((int) $u['id'] === $teacherId && ($u['role'] ?? '') === 'teacher') {
                    $u['password_hash'] = password_hash($newPassword, PASSWORD_DEFAULT);
                    $found              = true;
                    break;
                        }
                    }
                    unset($u);
                    if (! $found) {
                        throw new RuntimeException('Teacher account not found.');
                    }

                    saveUsers($users);
                    $message     = 'Teacher password reset successfully.';
                    $messageType = 'success';
                } elseif ($adminAction === 'delete_teacher') {
                    $teacherId    = (int) ($_POST['teacher_id'] ?? 0);
                    $deletedUser  = null;
                    $updatedUsers = [];
                    foreach ($users as $u) {
                        if ((int) ($u['id'] ?? 0) === $teacherId && ($u['role'] ?? '') === 'teacher') {
                    $deletedUser = $u;
                    continue;
                        }
                        $updatedUsers[] = $u;
                    }
                    if ($deletedUser === null) {
                        throw new RuntimeException('Teacher account not found.');
                    }

                    saveUsers($updatedUsers);
                    if ($activeOwnerId === $teacherId) {
                        $activeOwnerId               = (int) $loggedInUser['id'];
                        $_SESSION['active_owner_id'] = $activeOwnerId;
                        $activeOwner                 = $loggedInUser;
                        $bankFolder                  = $allQuestionBanksRoot . '/' . safeFolderKey($activeOwner['folder_key']);
                        $savedPapersFolder           = $allSavedPapersRoot . '/' . safeFolderKey($activeOwner['folder_key']);
                        $questionBanks               = getQuestionBanks($bankFolder);
                        [$savedPapersList, $existingFileNames] = collectSavedPapers($savedPapersFolder, $activeOwner['folder_key']);
                        $existingFileNamesJson                 = json_encode($existingFileNames);
                        $selectedBank                          = '';
                        $questions                             = [];
                        $newQuestionAutocompleteRows           = [];
                        $_SESSION['selected_bank']             = '';
                        $_SESSION['creating_new_bank']         = false;
                        $_SESSION['basket']                    = [];
                        $_SESSION['doc_config']                = [];
                        $_SESSION['section_order']             = [];
                        $_SESSION['section_heading']           = [];
                        $_SESSION['loaded_paper_path']         = '';
                    }
                    $message     = 'User "' . ($deletedUser['display_name'] ?? $deletedUser['username'] ?? '') . '" deleted successfully.';
                    $messageType = 'success';
                } elseif ($adminAction === 'toggle_basket_question_edit') {
                    $settings                               = loadAppSettings();
                    $newState                               = empty($settings['allow_basket_question_edit']);
                    $settings['allow_basket_question_edit'] = $newState;
                    saveAppSettings($settings);
                    $message     = 'Basket question editing for non-admin users is now ' . ($newState ? 'enabled' : 'disabled') . '.';
                    $messageType = 'success';
                }
            } catch (Throwable $e) {
                $message     = 'Could not update teacher account: ' . $e->getMessage();
                $messageType = 'error';
            }

            $_SESSION['flash_message'] = $message;
            $_SESSION['flash_type']    = $messageType;
            $_SESSION['flash_target']  = 'admin_teachers';
            $redirectUrl               = basename($_SERVER['PHP_SELF'])
                . ($selectedBank !== '' ? '?bank=' . urlencode($selectedBank) : '')
                . '#admin-teachers';
            header('Location: ' . $redirectUrl);
            exit;
        }

        /* Actions */
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && ! isset($_POST['import_bank']) && ! isset($_POST['admin_user_action']) && ! isset($_POST['change_password'])) {
            verifyCsrf();

            if (isset($_POST['section_order']) && is_array($_POST['section_order'])) {
                if (! isset($_SESSION['section_order']) || ! is_array($_SESSION['section_order'])) {
                    $_SESSION['section_order'] = [];
                }
                foreach ($_POST['section_order'] as $k => $v) {
                    $_SESSION['section_order'][(string) $k] = $v;
                }
            }
            if (isset($_POST['section_heading']) && is_array($_POST['section_heading'])) {
                if (! isset($_SESSION['section_heading']) || ! is_array($_SESSION['section_heading'])) {
                    $_SESSION['section_heading'] = [];
                }
                foreach ($_POST['section_heading'] as $k => $v) {
                    $_SESSION['section_heading'][(string) $k] = $v;
                }
            }

            // -- Background Auto-Save for Section Heading & Sort Order --
            if (isset($_POST['ajax_save_section_config'])) {
                header('Content-Type: application/json; charset=UTF-8');
                echo json_encode(['status' => 'ok']);
                exit;
            }

            if (isset($_POST['update_order'])) {
                $message        = 'Section configurations updated. Blueprint and Preview refreshed.';
                $messageType    = 'success';
                $scrollToBasket = true;
            }

            $chainedSaveMessage = '';

            // -- JSON Save to Server (Processed before load_paper / start_create_bank so Save & Continue chains seamlessly) --
            if (isset($_POST['save_json'])) {
                $basket = $_SESSION['basket'] ?? [];

                if (! $basket) {
                    $message     = 'Select or generate questions before saving.';
                    $messageType = 'error';
                } else {
                    try {
                        $title       = strtoupper(trim($_POST['paper_title'] ?? 'QUESTION PAPER'));
                        $school      = strtoupper(trim($_POST['school_name'] ?? strtoupper(SCHOOL_NAME)));
                        $className   = strtoupper(trim($_POST['class_name'] ?? ''));
                        $subjectName = strtoupper(trim($_POST['subject_name'] ?? ''));
                        $maxMarks    = trim($_POST['max_marks'] ?? '');
                        $fontName    = trim($_POST['doc_font'] ?? ($_SESSION['doc_config']['doc_font'] ?? 'Cambria'));

                        $_SESSION['doc_config']['paper_title']  = $title;
                        $_SESSION['doc_config']['school_name']  = $school;
                        $_SESSION['doc_config']['class_name']   = $className;
                        $_SESSION['doc_config']['subject_name'] = $subjectName;
                        $_SESSION['doc_config']['max_marks']    = $maxMarks;
                        $_SESSION['doc_config']['doc_font']     = $fontName;

                        $totalMarks = 0;
                        foreach ($basket as $q) {
                    $totalMarks += (int) $q['Marks'];
                        }

                        $totalQuestions = count($basket);

                        $groupedBasket = [];
                        foreach ($basket as $id => $q) {
                    $sec                   = getSectionKey($q);
                    $q['_BankId']          = $id; // Preserve question's index in the Question Bank
                    $groupedBasket[$sec][] = $q;
                        }

                        uksort($groupedBasket, function ($a, $b) {
                    $orderA = getSectionOrder($a);
                    $orderB = getSectionOrder($b);
                    if ($orderA === $orderB) {
                        return strnatcmp($a, $b);
                    }
                    return $orderA <=> $orderB;
                        });

                        $paperData = [
                    'metadata' => [
                        'school_name'     => $school,
                        'paper_title'     => $title,
                        'class_name'      => $className,
                        'subject_name'    => $subjectName,
                        'max_marks'       => $maxMarks,
                        'doc_font'        => $fontName,
                        'question_bank'   => $selectedBank, // Link QP to the active Question Bank
                        'total_marks'     => $totalMarks,
                        'total_questions' => $totalQuestions,
                        'generated_at'    => date('Y-m-d H:i:s'),
                    ],
                    'sections' => [],
                        ];

                        foreach ($groupedBasket as $sectionKey => $groupQuestions) {
                    $heading     = getSectionHeading($sectionKey);
                    $sectionData = [
                        'section_key'     => $sectionKey,
                        'section_heading' => $heading,
                        'questions'       => [],
                    ];

                    foreach ($groupQuestions as $q) {
                        unset($q['_ExcelRow'], $q['_ColMap']);
                        $sectionData['questions'][] = $q;
                    }
                    $paperData['sections'][] = $sectionData;
                        }

                        $saveFolder = $savedPapersFolder;
                        if (! is_dir($saveFolder) && ! mkdir($saveFolder, 0755, true) && ! is_dir($saveFolder)) {
                    throw new RuntimeException('The Question Paper save folder could not be created.');
                        }

                        if (! is_writable($saveFolder)) {
                    throw new RuntimeException('The Question Paper save folder is not writable.');
                        }

                        // If this Question Paper was loaded from a saved file, save silently
                        // back to that exact file. Otherwise create a new saved paper.
                        $loadedPaperPath     = trim((string) ($_SESSION['loaded_paper_path'] ?? ''));
                        $requestedSaveTarget = trim((string) ($_POST['save_target_path'] ?? ''));
                        $filePath            = '';
                        $fileName            = '';

                        if ($loadedPaperPath !== '' && $requestedSaveTarget === $loadedPaperPath) {
                    $allowedPrefix = 'saved_papers/' . safeFolderKey($activeOwner['folder_key']) . '/';
                    $candidatePath = __DIR__ . '/' . ltrim($loadedPaperPath, '/\\');
                    $realRoot      = realpath($saveFolder);
                    $realCandidate = file_exists($candidatePath) ? realpath($candidatePath) : false;
                    if ($realRoot && $realCandidate && is_file($realCandidate)
                        && str_starts_with($realCandidate, $realRoot . DIRECTORY_SEPARATOR)
                        && str_starts_with($loadedPaperPath, $allowedPrefix)) {
                        $filePath = $realCandidate;
                        $fileName = basename($filePath);
                    }
                        }

                        if ($filePath === '') {
                    $customFileName = trim((string) ($_POST['custom_filename'] ?? ''));
                    $customFileName = preg_replace('/\.json$/i', '', $customFileName);
                    $safeCustomName = preg_replace('/[^A-Za-z0-9._ -]/', '_', $customFileName);
                    $safeCustomName = trim((string) $safeCustomName, " ._-\t\r\n");

                    // A first-time save must always have a usable filename.
                    if ($safeCustomName === '') {
                        $safeCustomName = 'QuestionPaper';
                    }

                    $fileName = $safeCustomName . '.json';
                    $filePath = $saveFolder . DIRECTORY_SEPARATOR . $fileName;

                    // New QPs use the requested filename without a timestamp.
                    // If that filename already exists, create a numbered copy rather
                    // than silently replacing another new paper.
                    $suffix = 1;
                    while (file_exists($filePath)) {
                        $fileName = $safeCustomName . '_' . $suffix . '.json';
                        $filePath = $saveFolder . DIRECTORY_SEPARATOR . $fileName;
                        $suffix++;
                    }
                        }

                        $jsonToSave = json_encode($paperData, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
                        if ($jsonToSave === false) {
                    throw new RuntimeException('The Question Paper data could not be encoded.');
                        }

                        $bytesWritten = file_put_contents($filePath, $jsonToSave, LOCK_EX);
                        if ($bytesWritten === false) {
                    throw new RuntimeException('The Question Paper file could not be written.');
                        }

                        $_SESSION['loaded_paper_path'] = 'saved_papers/' . safeFolderKey($activeOwner['folder_key']) . '/' . basename($fileName);

                        $message     = 'Question paper successfully saved to your private folder: ' . h($activeOwner['display_name']) . '/' . $fileName;
                        $messageType = 'success';

                        // Refresh saved papers list for UI
                        [$savedPapersList, $existingFileNames] = collectSavedPapers($saveFolder, $activeOwner['folder_key']);
                        $existingFileNamesJson                 = json_encode($existingFileNames);
                        $scrollToBasket        = true;

                        // Handle chained action if triggered via the Save/Discard prompt modal
                        $afterSaveAction = trim((string) ($_POST['after_save_action'] ?? ''));
                        $afterSaveTarget = trim((string) ($_POST['after_save_target'] ?? ''));

                        if ($afterSaveAction === 'switch_bank') {
                    if ($afterSaveTarget === '' || in_array($afterSaveTarget, $questionBanks, true)) {
                        $_SESSION['basket']            = [];
                        $_SESSION['doc_config']        = [];
                        $_SESSION['section_order']     = [];
                        $_SESSION['section_heading']   = [];
                        $_SESSION['creating_new_bank'] = false;
                        // The old QP has just been saved; the newly selected bank must
                        // start with no loaded-paper target so the next Save asks for a new name.
                        $_SESSION['loaded_paper_path'] = '';
                        $_SESSION['selected_bank']     = $afterSaveTarget;
                        $selectedBank                  = $afterSaveTarget;
                        $questions                     = [];
                        $bankSwitchLoadError           = '';
                        if ($selectedBank !== '') {
                            try {
                                $questions = loadQuestionBank($bankFolder . '/' . basename($selectedBank));
                            } catch (Throwable $e) {
                                $questions           = [];
                                $bankSwitchLoadError = formatQuestionBankLoadError('Could not load Question Bank "' . $selectedBank . '".', $e, $selectedBank);
                            }
                        }
                        $resetFiltersOnBankSwitch   = true;
                        $scrollToBasket             = false;
                        $scrollToAvailableQuestions = ($selectedBank !== '' && $bankSwitchLoadError === '');
                        if ($bankSwitchLoadError !== '') {
                            $message    .= ' | ' . $bankSwitchLoadError;
                            $messageType = 'error';
                        } else {
                            $message .= ' | Basket cleared and loaded Question Bank: ' . ($selectedBank ?: 'None');
                        }
                    }
                        } elseif ($afterSaveAction === 'load_paper' && $afterSaveTarget !== '') {
                    $chainedSaveMessage        = $message;
                    $_POST['load_paper']       = '1';
                    $_POST['saved_paper_path'] = $afterSaveTarget;
                        } elseif ($afterSaveAction === 'create_new_qb') {
                    $chainedSaveMessage         = $message;
                    $_POST['start_create_bank'] = '1';
                        }
                    } catch (Throwable $e) {
                        $message     = 'Could not save the Question Paper: ' . $e->getMessage();
                        $messageType = 'error';
                    }
                }
            }

            // -- Start Creating a New Question Bank --
            if (isset($_POST['start_create_bank'])) {
                $_SESSION['creating_new_bank'] = true;
                $_SESSION['selected_bank']     = '';
                $_SESSION['basket']            = [];
                $_SESSION['doc_config']        = [];
                $_SESSION['section_order']     = [];
                $_SESSION['section_heading']   = [];
                $_SESSION['loaded_paper_path'] = '';
                $selectedBank                  = '';
                $questions                     = [];
                $resetFiltersOnBankSwitch      = true;
                $scrollToBasket                = false;
                $scrollToCreateQuestion        = true;
                $keepCreateQuestionOpen        = true;

                $initMsg     = 'New Question Bank initialized using the template header format (Qno, Chapter, Category, Marks, Difficulty, Question_Text, Option_A–D, Correct_Option, Answer_Text). Enter your first question below — you will be prompted to save the XLSX file.';
                $message     = $chainedSaveMessage !== '' ? ($chainedSaveMessage . ' | ' . $initMsg) : $initMsg;
                $messageType = 'success';
            }

            // -- Cancel Creating a New Question Bank --
            if (isset($_POST['cancel_create_bank'])) {
                $_SESSION['creating_new_bank'] = false;
                $message                       = 'New Question Bank creation cancelled.';
                $messageType                   = 'success';
            }

            // -- Load Saved JSON Paper (Also loads the linked Question Bank) --
            if (isset($_POST['load_paper']) && ! empty($_POST['saved_paper_path'])) {
                $relativePaper = (string) $_POST['saved_paper_path'];
                $allowedPrefix = 'saved_papers/' . safeFolderKey($activeOwner['folder_key']) . '/';
                $path          = __DIR__ . '/' . ltrim($relativePaper, '/\\');
                $realRoot      = realpath($savedPapersFolder);
                $realPath      = file_exists($path) ? realpath($path) : false;
                if ($realRoot && $realPath && str_starts_with($realPath, $realRoot . DIRECTORY_SEPARATOR) && str_starts_with($relativePaper, $allowedPrefix)) {
                    $json = json_decode(file_get_contents($path), true);
                    if ($json && isset($json['sections'])) {
                        $_SESSION['loaded_paper_path'] = $relativePaper;
                        $_SESSION['basket']            = [];
                        $_SESSION['section_order']     = [];
                        $_SESSION['section_heading']   = [];
                        $_SESSION['creating_new_bank'] = false;
                        $_SESSION['doc_config']        = $json['metadata'] ?? [];

                        $hasBankMeta = isset($json['metadata']) && array_key_exists('question_bank', $json['metadata']);
                        $linkedBank  = trim((string) ($json['metadata']['question_bank'] ?? ''));
                        $bankWarning = '';

                        // If older saved QP doesn't have question_bank metadata, try to auto-detect its QB
                        if (! $hasBankMeta && $linkedBank === '' && ! empty($questionBanks)) {
                    $sampleQ = null;
                    foreach ($json['sections'] as $sec) {
                        if (! empty($sec['questions'][0])) {
                            $sampleQ = $sec['questions'][0];
                            break;
                        }
                    }
                    if ($sampleQ !== null) {
                        foreach ($questionBanks as $candidateBank) {
                            try {
                                $candidateQs = ($candidateBank === $selectedBank && ! empty($questions))
                                    ? $questions
                                    : loadQuestionBank($bankFolder . '/' . basename($candidateBank));
                                foreach ($candidateQs as $cq) {
                                    if ($cq['Chapter'] === ($sampleQ['Chapter'] ?? '') && $cq['Question'] === ($sampleQ['Question'] ?? '')) {
                                        $linkedBank = $candidateBank;
                                        break 2;
                                    }
                                }
                            } catch (Throwable $e) {
                                continue;
                            }
                        }
                    }
                        }

                        // Load the linked Question Bank
                        if ($linkedBank !== '') {
                    if (in_array($linkedBank, $questionBanks, true)) {
                        $selectedBank              = $linkedBank;
                        $_SESSION['selected_bank'] = $selectedBank;
                        try {
                            $questions = loadQuestionBank($bankFolder . '/' . basename($selectedBank));
                        } catch (Throwable $e) {
                            $questions   = [];
                            $bankWarning = ' (Warning: ' . formatQuestionBankLoadError('Could not read linked Question Bank "' . $linkedBank . '".', $e, $linkedBank) . ')';
                        }
                    } else {
                        $selectedBank              = '';
                        $_SESSION['selected_bank'] = '';
                        $questions                 = [];
                        $bankWarning               = ' (Note: Linked Question Bank "' . $linkedBank . '" was not found in your folder.)';
                    }
                    $resetFiltersOnBankSwitch = true;
                        } elseif ($hasBankMeta && $linkedBank === '') {
                    $selectedBank              = '';
                    $_SESSION['selected_bank'] = '';
                    $questions                 = [];
                    $resetFiltersOnBankSwitch  = true;
                        }

                        $orderCounter    = 1;
                        $usedMatchedKeys = [];
                        foreach ($json['sections'] as $sec) {
                    $secKey = $sec['section_key'] ?? 'Uncategorized';
                    $hash   = md5($secKey);

                    if (isset($sec['section_heading'])) {
                        $_SESSION['section_heading'][$hash] = $sec['section_heading'];
                    }
                    $_SESSION['section_order'][$hash] = $orderCounter++;

                    if (isset($sec['questions']) && is_array($sec['questions'])) {
                        foreach ($sec['questions'] as $q) {
                            // Match saved question back to its index in the loaded Question Bank
                            $matchedKey = null;
                            if (isset($q['_BankId']) && is_numeric($q['_BankId'])) {
                                $candidateId = (int) $q['_BankId'];
                                if (isset($questions[$candidateId]) && ! isset($usedMatchedKeys[$candidateId])) {
                                    $bankQ = $questions[$candidateId];
                                    if ($bankQ['Chapter'] === ($q['Chapter'] ?? '') && $bankQ['QNo'] === ($q['QNo'] ?? '')) {
                                        $matchedKey = $candidateId;
                                    }
                                }
                            }
                            if ($matchedKey === null && ! empty($questions)) {
                                foreach ($questions as $qIdx => $bankQ) {
                                    if (isset($usedMatchedKeys[$qIdx])) {
                                        continue;
                                    }

                                    if ($bankQ['Chapter'] === ($q['Chapter'] ?? '') && $bankQ['Question'] === ($q['Question'] ?? '')) {
                                        $matchedKey = $qIdx;
                                        break;
                                    }
                                }
                            }
                            if ($matchedKey === null && ! empty($questions)) {
                                foreach ($questions as $qIdx => $bankQ) {
                                    if (isset($usedMatchedKeys[$qIdx])) {
                                        continue;
                                    }

                                    if (($q['QNo'] ?? '') !== '' && $bankQ['Chapter'] === ($q['Chapter'] ?? '') && $bankQ['QNo'] === ($q['QNo'] ?? '')) {
                                        $matchedKey = $qIdx;
                                        break;
                                    }
                                }
                            }

                            unset($q['_BankId'], $q['_ExcelRow'], $q['_ColMap']);
                            if ($matchedKey !== null) {
                                $usedMatchedKeys[$matchedKey] = true;
                                $loadId                       = $matchedKey;
                            } else {
                                $loadId = 'loaded_' . uniqid() . mt_rand(100, 999);
                            }
                            $_SESSION['basket'][$loadId] = $q;
                        }
                    }
                        }

                        $loadedMsg   = 'Saved paper' . ($selectedBank !== '' && $bankWarning === '' ? ' and linked Question Bank (' . $selectedBank . ')' : '') . ' loaded successfully!' . $bankWarning;
                        $message     = $chainedSaveMessage !== '' ? ($chainedSaveMessage . ' | ' . $loadedMsg) : $loadedMsg;
                        $messageType = $bankWarning === '' ? 'success' : 'error';
                        // After loading a QP, take the user directly to the generated preview.
                        $scrollToPreview = true;
                        $scrollToBasket  = false;
                    } else {
                        $message     = 'Invalid JSON paper format.';
                        $messageType = 'error';
                    }
                } else {
                    $message     = 'File not found on server.';
                    $messageType = 'error';
                }
            }

            // -- Delete Saved JSON Paper --
            if (isset($_POST['delete_paper']) && ! empty($_POST['saved_paper_path'])) {
                $pathToDelete  = (string) $_POST['saved_paper_path'];
                $allowedPrefix = 'saved_papers/' . safeFolderKey($activeOwner['folder_key']) . '/';
                $fullPath      = __DIR__ . '/' . ltrim($pathToDelete, '/\\');
                $realRoot      = realpath($savedPapersFolder);
                $realPath      = file_exists($fullPath) ? realpath($fullPath) : false;
                if ($realRoot && $realPath && str_starts_with($realPath, $realRoot . DIRECTORY_SEPARATOR) && str_starts_with($pathToDelete, $allowedPrefix)) {
                    if (file_exists($fullPath)) {
                        $dir = dirname($fullPath);
                        unlink($fullPath);

                        $filesInDir = array_diff(scandir($dir), ['.', '..']);
                        if (empty($filesInDir)) {
                    rmdir($dir);
                        }

                        $message     = 'Saved paper deleted successfully.';
                        $messageType = 'success';

                        // Refresh saved papers list after deletion
                        [$savedPapersList, $existingFileNames] = collectSavedPapers($savedPapersFolder, $activeOwner['folder_key']);
                        $existingFileNamesJson                 = json_encode($existingFileNames);
                    } else {
                        $message     = 'File not found on server.';
                        $messageType = 'error';
                    }
                } else {
                    $message     = 'Invalid file path.';
                    $messageType = 'error';
                }
            }

            if (isset($_POST['add'])) {
                $id = (int) $_POST['add'];
                if (isset($questions[$id])) {
                    $_SESSION['basket'][$id] = $questions[$id];
                    $justAddedId             = (string) $id;
                    $scrollToPreview         = true;
                }
            }

            if (isset($_POST['bulk_add']) && ! empty($_POST['bulk_ids']) && is_array($_POST['bulk_ids'])) {
                $addedCount = 0;
                foreach ($_POST['bulk_ids'] as $bid) {
                    $id = (int) $bid;
                    if (isset($questions[$id])) {
                        $_SESSION['basket'][$id] = $questions[$id];
                        $justAddedId             = (string) $id;
                        $addedCount++;
                    }
                }
                if ($addedCount > 0) {
                    $message         = $addedCount . ' question(s) successfully added to the basket.';
                    $messageType     = 'success';
                    $scrollToPreview = true;
                }
            }

            if (isset($_POST['remove'])) {
                $id = (string) $_POST['remove'];
                unset($_SESSION['basket'][$id]);
                $scrollToBasket = true;
            }

            // -- Bulk Remove from Basket --
            if (isset($_POST['bulk_remove']) && ! empty($_POST['basket_ids']) && is_array($_POST['basket_ids'])) {
                $removedCount = 0;
                foreach ($_POST['basket_ids'] as $bid) {
                    unset($_SESSION['basket'][(string) $bid]);
                    $removedCount++;
                }
                if ($removedCount > 0) {
                    $message     = $removedCount . ' question(s) successfully removed from the basket.';
                    $messageType = 'success';
                }
                $scrollToBasket = true;
            }

            if (isset($_POST['edit_id'])) {
                if (! canEditBasketQuestions()) {
                    $message        = 'Editing questions in the basket is disabled by the Administrator.';
                    $messageType    = 'error';
                    $scrollToBasket = true;
                } else {
                    $editId          = (string) $_POST['edit_id'];
                    $editingBasketId = $editId;
                    $scrollToBasket  = false;
                }
            }

            if (isset($_POST['cancel_edit'])) {
                $focusBasketId  = (string) ($_POST['cancel_edit'] ?? '');
                $scrollToBasket = true;
            }

            if (isset($_POST['save_edit'])) {
                if (! canEditBasketQuestions()) {
                    $message        = 'Editing questions in the basket is disabled by the Administrator.';
                    $messageType    = 'error';
                    $scrollToBasket = true;
                } else {
                    $idToSave = (string) $_POST['save_edit'];
                    if (isset($_SESSION['basket'][$idToSave])) {
                        $_SESSION['basket'][$idToSave]['Question']   = sanitizeQuestionHtml((string) ($_POST['edited_question'] ?? ($_POST['edited_bank_question'] ?? '')));
                        $_SESSION['basket'][$idToSave]['OptionA']    = trim($_POST['edited_option_a'] ?? ($_POST['edited_bank_option_a'] ?? ''));
                        $_SESSION['basket'][$idToSave]['OptionB']    = trim($_POST['edited_option_b'] ?? ($_POST['edited_bank_option_b'] ?? ''));
                        $_SESSION['basket'][$idToSave]['OptionC']    = trim($_POST['edited_option_c'] ?? ($_POST['edited_bank_option_c'] ?? ''));
                        $_SESSION['basket'][$idToSave]['OptionD']    = trim($_POST['edited_option_d'] ?? ($_POST['edited_bank_option_d'] ?? ''));
                        $_SESSION['basket'][$idToSave]['Category']   = trim($_POST['edited_category'] ?? ($_POST['edited_bank_category'] ?? $_SESSION['basket'][$idToSave]['Category']));
                        $_SESSION['basket'][$idToSave]['Marks']      = trim($_POST['edited_marks'] ?? ($_POST['edited_bank_marks'] ?? $_SESSION['basket'][$idToSave]['Marks']));
                        $_SESSION['basket'][$idToSave]['Difficulty'] = trim($_POST['edited_difficulty'] ?? ($_POST['edited_bank_difficulty'] ?? $_SESSION['basket'][$idToSave]['Difficulty']));
                        $justAddedId                                 = $idToSave;
                        $focusBasketId                               = $idToSave;
                    }
                    $scrollToBasket = true;
                }
            }

            if (isset($_POST['clear_basket'])) {
                $_SESSION['basket']          = [];
                $_SESSION['doc_config']      = [];
                $_SESSION['section_order']   = [];
                $_SESSION['section_heading'] = [];
                // Clearing the paper starts a genuinely new Question Paper.
                // Do not let a previously loaded QP path suppress the filename dialog.
                $_SESSION['loaded_paper_path'] = '';
            }

            if (isset($_POST['edit_bank_id'])) {
                $editBankId       = (string) $_POST['edit_bank_id'];
                $justEditedBankId = $editBankId;
                $scrollToBasket   = false;
            }

            if (isset($_POST['cancel_bank_edit'])) {
                $cancelBankId = (string) $_POST['cancel_bank_edit'];
                if (isset($questions[(int) $cancelBankId])) {
                    $justEditedBankId = $cancelBankId;
                }
                $editBankId = null;
            }

            // -- Inline bulk metadata edits from Available Questions --
            if (isset($_POST['save_bank_meta'])) {
                $idToSave  = (int) $_POST['save_bank_meta'];
                $metaField = trim((string) ($_POST['meta_field'] ?? ''));
                $newValue    = trim((string) ($_POST['edited_bank_meta'] ?? ''));
                // Preserve the exact casing entered in inline metadata edits.
                $allowedMeta = ['Category' => 'Category', 'Marks' => 'Marks', 'Difficulty' => 'Difficulty'];
                if (! isset($questions[$idToSave]) || ! isset($allowedMeta[$metaField])) {
                    $message     = 'Invalid metadata edit request.';
                    $messageType = 'error';
                } elseif ($newValue === '') {
                    $message     = $metaField . ' cannot be empty.';
                    $messageType = 'error';
                } elseif ($metaField === 'Marks' && (! is_numeric($newValue) || (float) $newValue <= 0 || ! is_finite((float) $newValue))) {
                    $message     = 'Marks must be a positive numeric value.';
                    $messageType = 'error';
                } else {
                    $columnKey = $allowedMeta[$metaField];
                    $oldValue  = trim((string) ($questions[$idToSave][$columnKey] ?? ''));
                    $metaCol   = $questions[$idToSave]['_ColMap'][$columnKey] ?? null;
                    $path      = $bankFolder . '/' . basename($selectedBank);
                    try {
                        if (! $metaCol) {
                    throw new RuntimeException('Excel column not detected.');
                        }

                        $spreadsheet = IOFactory::load($path);
                        $sheet       = getQuestionsSheet($spreadsheet);

                        // Difficulty and Marks are question-specific: update only
                        // the selected question's Excel row and its linked Basket copy.
                        // Do not replace the same value on unrelated questions.
                        if ($metaField === 'Difficulty' || $metaField === 'Marks') {
                    $rowNum = $questions[$idToSave]['_ExcelRow'] ?? null;
                    if (! $rowNum) {
                        throw new RuntimeException('Question row not detected.');
                    }

                    $sheet->setCellValue($metaCol . $rowNum, $newValue);
                    if (isset($_SESSION['basket'][$idToSave])) {
                        $_SESSION['basket'][$idToSave][$columnKey] = $newValue;
                    }
                        } else {
                    // Category retains its existing bulk-update behavior
                    // across matching values in the XLSX column.
                    for ($excelRow = 2, $highestRow = $sheet->getHighestRow(); $excelRow <= $highestRow; $excelRow++) {
                        if (trim((string) $sheet->getCell($metaCol . $excelRow)->getValue()) === $oldValue) {
                            $sheet->setCellValue($metaCol . $excelRow, $newValue);
                        }
                    }
                    foreach ($_SESSION['basket'] as $basketId => $basketQuestion) {
                        if (trim((string) ($basketQuestion[$columnKey] ?? '')) === $oldValue) {
                            $_SESSION['basket'][$basketId][$columnKey] = $newValue;
                        }
                    }
                        }

                        IOFactory::createWriter($spreadsheet, 'Xlsx')->save($path);
                        if ($metaField === 'Difficulty' || $metaField === 'Marks') {
                    $questions[$idToSave][$columnKey] = $newValue;
                    updateCachedQuestionInSqlite($path, $idToSave, $questions[$idToSave]);
                        } else {
                    foreach ($questions as $qIdx => $bankQ) {
                        if (trim((string) ($bankQ[$columnKey] ?? '')) === $oldValue) {
                            $questions[$qIdx][$columnKey] = $newValue;
                        }
                    }
                    $questions = syncQuestionBankToSqlite($path, $questions);
                        }
                        $newQuestionAutocompleteRows = buildAutocompleteRows($questions);

                        $justEditedBankId = $idToSave;
                        $message          = ($metaField === 'Difficulty' || $metaField === 'Marks')
                    ? $metaField . ' updated for this question.'
                    : $metaField . ' updated successfully across the question bank.';
                        $messageType = 'success';
                    } catch (Throwable $e) {
                        $message     = 'Could not save the ' . strtolower($metaField) . '. Ensure the Excel file is writable.';
                        $messageType = 'error';
                    }
                }
            }

            // -- Inline Chapter edit from Available Questions --
            if (isset($_POST['save_bank_chapter'])) {
                $idToSave = (int) $_POST['save_bank_chapter'];
                if (isset($questions[$idToSave])) {
                    $newChapter = trim((string) ($_POST['edited_bank_chapter'] ?? ''));
                    // Preserve the exact casing entered in inline Chapter edits.
                    if ($newChapter === '') {
                        $message     = 'Chapter cannot be empty.';
                        $messageType = 'error';
                    } else {
                        $rowNum     = $questions[$idToSave]['_ExcelRow'];
                        $chapterCol = $questions[$idToSave]['_ColMap']['Chapter'] ?? 'B';
                        $oldChapter = trim((string) ($questions[$idToSave]['Chapter'] ?? ''));
                        $path       = $bankFolder . '/' . basename($selectedBank);
                        try {
                    $spreadsheet = IOFactory::load($path);
                    $sheet       = getQuestionsSheet($spreadsheet);

                    // Chapter names are shared values in the Chapter column.
                    // Renaming one chapter therefore updates every matching
                    // cell in that column, keeping the whole bank consistent.
                    $highestRow = $sheet->getHighestRow();
                    for ($excelRow = 2; $excelRow <= $highestRow; $excelRow++) {
                        $existingChapter = trim((string) $sheet->getCell($chapterCol . $excelRow)->getValue());
                        if ($existingChapter === $oldChapter) {
                            $sheet->setCellValue($chapterCol . $excelRow, $newChapter);
                        }
                    }

                    $writer = IOFactory::createWriter($spreadsheet, 'Xlsx');
                    $writer->save($path);

                    // Keep all references in the current question paper basket
                    // synchronized with the renamed chapter too.
                    foreach ($_SESSION['basket'] as $basketId => $basketQuestion) {
                        if (trim((string) ($basketQuestion['Chapter'] ?? '')) === $oldChapter) {
                            $_SESSION['basket'][$basketId]['Chapter'] = $newChapter;
                        }
                    }

                    foreach ($questions as $qIdx => $bankQ) {
                        if (trim((string) ($bankQ['Chapter'] ?? '')) === $oldChapter) {
                            $questions[$qIdx]['Chapter'] = $newChapter;
                        }
                    }
                    $questions                   = syncQuestionBankToSqlite($path, $questions);
                    $newQuestionAutocompleteRows = buildAutocompleteRows($questions);
                    $justEditedBankId = $idToSave;
                    $message          = 'Chapter updated successfully.';
                    $messageType      = 'success';
                        } catch (Throwable $e) {
                    $message     = 'Could not save the chapter. Ensure the Excel file is writable.';
                    $messageType = 'error';
                        }
                    }
                }
            }

            if (isset($_POST['save_bank_edit'])) {
                $idToSave = (int) $_POST['save_bank_edit'];
                if (isset($questions[$idToSave])) {
                    $newText = sanitizeQuestionHtml((string) ($_POST['edited_bank_question'] ?? ''));
                    $newOptA = trim($_POST['edited_bank_option_a'] ?? '');
                    $newOptB = trim($_POST['edited_bank_option_b'] ?? '');
                    $newOptC = trim($_POST['edited_bank_option_c'] ?? '');
                    $newOptD = trim($_POST['edited_bank_option_d'] ?? '');

                    // New editable fields
                    // Preserve Category casing when editing a question.
                    $newCat   = trim($_POST['edited_bank_category'] ?? '');
                    $newMarks = strtoupper(trim($_POST['edited_bank_marks'] ?? ''));
                    $newDiff  = strtoupper(trim($_POST['edited_bank_difficulty'] ?? ''));

                    $rowNum  = $questions[$idToSave]['_ExcelRow'];
                    $qCol    = $questions[$idToSave]['_ColMap']['Question'] ?? 'F';
                    $optACol = $questions[$idToSave]['_ColMap']['OptionA'] ?? 'G';
                    $optBCol = $questions[$idToSave]['_ColMap']['OptionB'] ?? 'H';
                    $optCCol = $questions[$idToSave]['_ColMap']['OptionC'] ?? 'I';
                    $optDCol = $questions[$idToSave]['_ColMap']['OptionD'] ?? 'J';

                    // Map columns for the new fields
                    $catCol   = $questions[$idToSave]['_ColMap']['Category'] ?? 'C';
                    $marksCol = $questions[$idToSave]['_ColMap']['Marks'] ?? 'D';
                    $diffCol  = $questions[$idToSave]['_ColMap']['Difficulty'] ?? 'E';

                    $path = $bankFolder . '/' . basename($selectedBank);

                    try {
                        $spreadsheet = IOFactory::load($path);
                        $sheet       = getQuestionsSheet($spreadsheet);
                        $sheet->setCellValue($qCol . $rowNum, $newText);
                        if ($optACol) {
                    $sheet->setCellValue($optACol . $rowNum, $newOptA);
                        }

                        if ($optBCol) {
                    $sheet->setCellValue($optBCol . $rowNum, $newOptB);
                        }

                        if ($optCCol) {
                    $sheet->setCellValue($optCCol . $rowNum, $newOptC);
                        }

                        if ($optDCol) {
                    $sheet->setCellValue($optDCol . $rowNum, $newOptD);
                        }

                        // Write new fields to Excel
                        if ($catCol) {
                    $sheet->setCellValue($catCol . $rowNum, $newCat);
                        }

                        if ($marksCol) {
                    $sheet->setCellValue($marksCol . $rowNum, $newMarks);
                        }

                        if ($diffCol) {
                    $sheet->setCellValue($diffCol . $rowNum, $newDiff);
                        }

                        $writer = IOFactory::createWriter($spreadsheet, 'Xlsx');
                        $writer->save($path);

                        $questions[$idToSave]['Question'] = $newText;
                        $questions[$idToSave]['OptionA']  = $newOptA;
                        $questions[$idToSave]['OptionB']  = $newOptB;
                        $questions[$idToSave]['OptionC']  = $newOptC;
                        $questions[$idToSave]['OptionD']  = $newOptD;

                        // Update new fields in memory
                        $questions[$idToSave]['Category']   = $newCat;
                        $questions[$idToSave]['Marks']      = $newMarks;
                        $questions[$idToSave]['Difficulty'] = $newDiff;

                        if (isset($_SESSION['basket'][$idToSave])) {
                    $_SESSION['basket'][$idToSave]['Question'] = $newText;
                    $_SESSION['basket'][$idToSave]['OptionA']  = $newOptA;
                    $_SESSION['basket'][$idToSave]['OptionB']  = $newOptB;
                    $_SESSION['basket'][$idToSave]['OptionC']  = $newOptC;
                    $_SESSION['basket'][$idToSave]['OptionD']  = $newOptD;
                    // Update new fields in basket
                    $_SESSION['basket'][$idToSave]['Category']   = $newCat;
                    $_SESSION['basket'][$idToSave]['Marks']      = $newMarks;
                    $_SESSION['basket'][$idToSave]['Difficulty'] = $newDiff;
                        }

                        // Update SQLite cache directly for this edited question row
                        // and keep autocomplete values synchronized without re-parsing XLSX.
                        updateCachedQuestionInSqlite($path, $idToSave, $questions[$idToSave]);
                        $newQuestionAutocompleteRows = buildAutocompleteRows($questions);

                        $editBankId       = null;
                        $justEditedBankId = $idToSave;
                        $message          = 'Question bank updated successfully.';
                        $messageType      = 'success';
                    } catch (Throwable $e) {
                        $message     = 'Could not save the edited question. Ensure the Excel file is writable.';
                        $messageType = 'error';
                    }
                }
            }

            // -- Add New Question to Bank (Creates new XLSX from template on 1st question if in new-bank mode) --
            if (isset($_POST['add_new_question_to_bank']) && ($selectedBank !== '' || ! empty($_SESSION['creating_new_bank']) || trim((string) ($_POST['new_bank_filename'] ?? '')) !== '')) {
                $isFirstQuestionNewFile = ($selectedBank === '');

                try {
                    if ($isFirstQuestionNewFile) {
                        $rawBankName = trim((string) ($_POST['new_bank_filename'] ?? ''));
                        if ($rawBankName === '') {
                    $rawBankName = 'QuestionBank_' . date('Ymd_His') . '.xlsx';
                        }

                        $safeBankName = preg_replace('/[^A-Za-z0-9._ -]/', '_', $rawBankName);
                        $safeBankName = trim((string) $safeBankName, ' ._');
                        if ($safeBankName === '') {
                    $safeBankName = 'QuestionBank_' . date('Ymd_His');
                        }
                        if (strtolower(pathinfo($safeBankName, PATHINFO_EXTENSION)) !== 'xlsx') {
                    $safeBankName .= '.xlsx';
                        }

                        $path        = $bankFolder . '/' . basename($safeBankName);
                        $spreadsheet = createTemplateSpreadsheet();
                        $sheet       = getQuestionsSheet($spreadsheet);
                    } else {
                        $safeBankName = basename($selectedBank);
                        $path         = $bankFolder . '/' . $safeBankName;
                        $spreadsheet  = IOFactory::load($path);
                        $sheet        = getQuestionsSheet($spreadsheet);
                    }

                    // Find the next empty row
                    $highestRow = $sheet->getHighestDataRow();
                    $nextRow    = $highestRow + 1;

                    // Detect column maps from template / existing sheet
                    $data   = $sheet->toArray(null, true, true, true);
                    $detect = detectColumnMap($data);
                    $colMap = $detect['map'];

                    if (empty($colMap)) {
                        $colMap = [
                    'QNo'           => 'A',
                    'Chapter'       => 'B',
                    'Category'      => 'C',
                    'Marks'         => 'D',
                    'Difficulty'    => 'E',
                    'Question'      => 'F',
                    'OptionA'       => 'G',
                    'OptionB'       => 'H',
                    'OptionC'       => 'I',
                    'OptionD'       => 'J',
                    'CorrectOption' => 'K',
                    'Answer'        => 'L',
                    'AnswerText'    => 'L',
                        ];
                    }

                    $newQno        = trim((string) ($_POST['new_qno'] ?? ''));
                    $newChapter    = strtoupper(trim((string) ($_POST['new_chapter'] ?? '')));
                    $newCategory   = strtoupper(trim((string) ($_POST['new_category'] ?? '')));
                    $newMarks      = trim((string) ($_POST['new_marks'] ?? ''));
                    $newDifficulty = strtoupper(trim((string) ($_POST['new_difficulty'] ?? '')));

                    if ($newMarks === '' || ! is_numeric($newMarks) || ! is_finite((float) $newMarks) || (float) $newMarks <= 0) {
                        throw new InvalidArgumentException('Marks must be a positive numeric value greater than 0.');
                    }
                    $newQuestion   = sanitizeQuestionHtml((string) ($_POST['new_question'] ?? ''));
                    $newOptA       = trim((string) ($_POST['new_opt_a'] ?? ''));
                    $newOptB       = trim((string) ($_POST['new_opt_b'] ?? ''));
                    $newOptC       = trim((string) ($_POST['new_opt_c'] ?? ''));
                    $newOptD       = trim((string) ($_POST['new_opt_d'] ?? ''));
                    $newCorrectOpt = trim((string) ($_POST['new_correct_option'] ?? ''));
                    $newAnswer     = trim((string) ($_POST['new_answer'] ?? ''));

                    if ($newQno === '') {
                        $newQno = (string) max(1, $nextRow - ($detect['row'] ?? 1));
                    }

                    // Write the new values to the Excel sheet
                    if (isset($colMap['QNo'])) {
                        $sheet->setCellValue($colMap['QNo'] . $nextRow, $newQno);
                    }

                    if (isset($colMap['Chapter'])) {
                        $sheet->setCellValue($colMap['Chapter'] . $nextRow, $newChapter);
                    }

                    if (isset($colMap['Category'])) {
                        $sheet->setCellValue($colMap['Category'] . $nextRow, $newCategory);
                    }

                    if (isset($colMap['Marks'])) {
                        $sheet->setCellValue($colMap['Marks'] . $nextRow, $newMarks);
                    }

                    if (isset($colMap['Difficulty'])) {
                        $sheet->setCellValue($colMap['Difficulty'] . $nextRow, $newDifficulty);
                    }

                    if (isset($colMap['Question'])) {
                        $sheet->setCellValue($colMap['Question'] . $nextRow, $newQuestion);
                    }

                    if (isset($colMap['OptionA'])) {
                        $sheet->setCellValue($colMap['OptionA'] . $nextRow, $newOptA);
                    }

                    if (isset($colMap['OptionB'])) {
                        $sheet->setCellValue($colMap['OptionB'] . $nextRow, $newOptB);
                    }

                    if (isset($colMap['OptionC'])) {
                        $sheet->setCellValue($colMap['OptionC'] . $nextRow, $newOptC);
                    }

                    if (isset($colMap['OptionD'])) {
                        $sheet->setCellValue($colMap['OptionD'] . $nextRow, $newOptD);
                    }

                    if (isset($colMap['CorrectOption'])) {
                        $sheet->setCellValue($colMap['CorrectOption'] . $nextRow, $newCorrectOpt);
                    }

                    if (isset($colMap['Answer'])) {
                        $ansToWrite = $newAnswer !== '' ? $newAnswer : ($colMap['Answer'] === ($colMap['CorrectOption'] ?? '') ? $newCorrectOpt : '');
                        $sheet->setCellValue($colMap['Answer'] . $nextRow, $ansToWrite);
                    }

                    $writer = IOFactory::createWriter($spreadsheet, 'Xlsx');
                    $writer->save($path);

                    if ($isFirstQuestionNewFile) {
                        $selectedBank                  = $safeBankName;
                        $_SESSION['selected_bank']     = $selectedBank;
                        $_SESSION['creating_new_bank'] = false;
                        $questionBanks                 = getQuestionBanks($bankFolder);
                        $message                       = 'New Question Bank "' . $safeBankName . '" saved and first question added successfully!';
                    } else {
                        $message = 'New question successfully added to "' . $safeBankName . '"!';
                    }
                    $messageType            = 'success';
                    $keepCreateQuestionOpen = true;

                    // Update memory and SQLite cache directly so the UI and
                    // Create & Add New Question autocomplete reflect the new row immediately.
                    $ansToSync = $newAnswer !== '' ? $newAnswer : $newCorrectOpt;
                    $newRowItem = [
                        'Chapter'       => $newChapter,
                        'QNo'           => $newQno,
                        'Category'      => $newCategory,
                        'Marks'         => $newMarks,
                        'Difficulty'    => $newDifficulty,
                        'Question'      => trim((string) $newQuestion),
                        'OptionA'       => $newOptA,
                        'OptionB'       => $newOptB,
                        'OptionC'       => $newOptC,
                        'OptionD'       => $newOptD,
                        'CorrectOption' => $newCorrectOpt !== '' ? $newCorrectOpt : $ansToSync,
                        'AnswerText'    => $newAnswer !== '' ? $newAnswer : $ansToSync,
                        'Answer'        => $ansToSync,
                        '_ExcelRow'     => $nextRow,
                        '_ColMap'       => $colMap,
                    ];

                    if (trim(strip_tags($newRowItem['Question'])) !== '') {
                        if ($isFirstQuestionNewFile) {
                            $questions = [$newRowItem];
                            $questions = syncQuestionBankToSqlite($path, $questions);
                        } else {
                            $questions[] = $newRowItem;
                            $newIndex    = (int) array_key_last($questions);
                            updateCachedQuestionInSqlite($path, $newIndex, $newRowItem);
                        }
                    } else {
                        $questions = syncQuestionBankToSqlite($path);
                    }
                    $newQuestionAutocompleteRows = buildAutocompleteRows($questions);

                } catch (Throwable $e) {
                    $message = ($e instanceof InvalidArgumentException)
                        ? $e->getMessage()
                        : 'Could not save the question to the Excel file. Ensure the question_banks folder is writable and the file is not open elsewhere.';
                    $messageType = 'error';
                }
            }

            // -- DOCX Export (Feature 1, 2, 6 Integrated) --
            if (isset($_POST['export']) || isset($_POST['export_answers'])) {
                $basket      = $_SESSION['basket'] ?? [];
                $isAnswerKey = isset($_POST['export_answers']);

                if (! $basket) {
                    $message     = 'Select or generate questions before exporting.';
                    $messageType = 'error';
                } else {
                    $title       = strtoupper(trim($_POST['paper_title'] ?? 'QUESTION PAPER'));
                    $school      = strtoupper(trim($_POST['school_name'] ?? strtoupper(SCHOOL_NAME)));
                    $className   = strtoupper(trim($_POST['class_name'] ?? ''));
                    $subjectName = strtoupper(trim($_POST['subject_name'] ?? ''));
                    $fontName    = trim($_POST['doc_font'] ?? 'Cambria');

                    $_SESSION['doc_config']['paper_title']  = $title;
                    $_SESSION['doc_config']['school_name']  = $school;
                    $_SESSION['doc_config']['class_name']   = $className;
                    $_SESSION['doc_config']['subject_name'] = $subjectName;
                    $_SESSION['doc_config']['doc_font']     = $fontName;

                    $phpWord = new PhpWord();
                    WordSettings::setOutputEscapingEnabled(true);
                    $phpWord->setDefaultFontName($fontName);
                    $phpWord->setDefaultFontSize(10);

                    $section = $phpWord->addSection([
                        'pageSizeW'    => 11906,
                        'pageSizeH'    => 16838,
                        'marginTop'    => 720,
                        'marginBottom' => 720,
                        'marginLeft'   => 850,
                        'marginRight'  => 850,
                        'headerHeight' => 350,
                        'footerHeight' => 350,
                    ]);

                    $footer = $section->addFooter();
                    $footer->addPreserveText(
                        'Page {PAGE} of {NUMPAGES}',
                        ['size' => 8],
                        ['alignment' => Jc::CENTER, 'spaceBefore' => 0, 'spaceAfter' => 0]
                    );

                    $section->addText(
                        cleanWordText($school),
                        ['bold' => true, 'size' => 15],
                        ['alignment' => Jc::CENTER, 'spaceBefore' => 0, 'spaceAfter' => 45, 'keepNext' => true]
                    );

                    $displayTitle = $isAnswerKey ? ($title . ' - ANSWER KEY') : $title;
                    $section->addText(
                        cleanWordText($displayTitle),
                        ['bold' => true, 'size' => 13.5],
                        ['alignment' => Jc::CENTER, 'spaceBefore' => 0, 'spaceAfter' => 35, 'keepNext' => true]
                    );

                    $totalMarks = 0;
                    foreach ($basket as $q) {
                        $totalMarks += (int) $q['Marks'];
                    }
                    $totalQuestions = count($basket);
                    $displayQsMarks = $totalQuestions . ' Qs / ' . $totalMarks . ' Marks';

                    $meta = $section->addTable([
                        'borderSize'  => 0,
                        'borderColor' => 'FFFFFF',
                        'cellMargin'  => 0,
                        'cellSpacing' => 0,
                        'width'       => 100 * 50,
                        'unit'        => 'pct',
                    ]);
                    $meta->addRow(null, ['cantSplit' => true]);
                    $meta->addCell(3000, ['borderSize' => 0])->addText(
                        'Class: ' . cleanWordText($className),
                        ['bold' => true, 'size' => 10],
                        ['alignment' => Jc::START, 'spaceAfter' => 0]
                    );
                    $meta->addCell(3000, ['borderSize' => 0])->addText(
                        'Subject: ' . cleanWordText($subjectName),
                        ['bold' => true, 'size' => 10],
                        ['alignment' => Jc::CENTER, 'spaceAfter' => 0]
                    );
                    $meta->addCell(3000, ['borderSize' => 0])->addText(
                        cleanWordText($displayQsMarks),
                        ['bold' => true, 'size' => 10],
                        ['alignment' => Jc::END, 'spaceAfter' => 0]
                    );
                    $section->addText('', ['size' => 2], [
                        'spaceBefore'       => 0,
                        'spaceAfter'        => 55,
                        'borderBottomSize'  => 6,
                        'borderBottomColor' => 'B7B7B7',
                    ]);

                    $groupedBasket = [];
                    foreach ($basket as $q) {
                        $sec                   = getSectionKey($q);
                        $groupedBasket[$sec][] = $q;
                    }

                    uksort($groupedBasket, function ($a, $b) {
                        $orderA = getSectionOrder($a);
                        $orderB = getSectionOrder($b);
                        if ($orderA === $orderB) {
                    return strnatcmp($a, $b);
                        }
                        return $orderA <=> $orderB;
                    });

                    $qIndex               = 1;
                    $sectionCount         = count($groupedBasket);
                    $currentSectionNumber = 0;

                    foreach ($groupedBasket as $sectionKey => $groupQuestions) {
                        $currentSectionNumber++;
                        $sectionRoman = sectionOrderRoman($currentSectionNumber - 1);
                        $heading      = getSectionHeading($sectionKey);
                        $marksSummary = getSectionMarksSummary($groupQuestions);

                        $section->addText(
                    $sectionRoman . '. ' . $heading . ' ' . $marksSummary,
                    ['bold' => true, 'size' => 11],
                    [
                        'spaceBefore'       => $currentSectionNumber === 1 ? 40 : 80,
                        'spaceAfter'        => 35,
                        'keepNext'          => true,
                        'borderBottomSize'  => 4,
                        'borderBottomColor' => 'D9D9D9',
                    ]
                        );

                        foreach ($groupQuestions as $q) {
                    if ($isAnswerKey) {
                        $ans = trim((string) $q['Answer']);
                        if ($ans === '') {
                            $ans = '________________________________________';
                        }
                        $section->addText(
                            $qIndex++ . '. ' . cleanWordText($ans),
                            ['size' => 10],
                            [
                                'spaceBefore' => 0,
                                'spaceAfter'  => 0,
                                'lineHeight'  => 1.0,
                                'indentation' => ['left' => 480, 'hanging' => 480],
                            ]
                        );
                    } else {
                        addQuestionToWord($phpWord, $q, $qIndex++);
                    }
                        }

                        // One blank line after each main section, and no blank line between questions.
                        if ($currentSectionNumber < $sectionCount) {
                    $section->addText(
                        ' ',
                        ['size' => 10],
                        ['spaceBefore' => 0, 'spaceAfter' => 0, 'lineHeight' => 1.0]
                    );
                        }
                    }

                    // Build the DOCX in a temporary absolute path and send only the
                    // binary document to the browser. Any PHP warnings/notices must not
                    // be allowed to become part of the DOCX response.
                    $fileName = ($isAnswerKey ? 'AnswerKey_' : 'QuestionPaper_') . date('Ymd_His') . '.docx';
                    $tempDocx = tempnam(sys_get_temp_dir(), 'qpg_');

                    if ($tempDocx === false) {
                        $message     = 'Could not create a temporary file for the Word DOCX. Please check the server temporary folder permissions.';
                        $messageType = 'error';
                        goto docx_export_done;
                    }

                    try {
                        $writer = WordIOFactory::createWriter($phpWord, 'Word2007');
                        $writer->save($tempDocx);
                    } catch (Throwable $e) {
                        $message     = 'Could not generate the Word DOCX file. Please check the selected questions for unsupported content.';
                        $messageType = 'error';
                        if (file_exists($tempDocx)) {
                    @unlink($tempDocx);
                        }
                        goto docx_export_done;
                    }

                    if (! file_exists($tempDocx) || filesize($tempDocx) === 0) {
                        $message     = 'The Word DOCX file could not be created.';
                        $messageType = 'error';
                        if (file_exists($tempDocx)) {
                    @unlink($tempDocx);
                        }
                        goto docx_export_done;
                    }

                    // Remove anything buffered before the binary response.
                    while (ob_get_level() > 0) {
                        ob_end_clean();
                    }

                    header('Content-Description: File Transfer');
                    header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
                    header('Content-Disposition: attachment; filename="' . basename($fileName) . '"');
                    header('Content-Transfer-Encoding: binary');
                    header('Expires: 0');
                    header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
                    header('Pragma: public');
                    header('Content-Length: ' . filesize($tempDocx));
                    readfile($tempDocx);
                    @unlink($tempDocx);
                    exit;

                    docx_export_done:
                    // DOCX generation failed; continue rendering the normal page so the
                    // error message can be displayed instead of returning a corrupt file.
                }
            }
        }

        $isCreatingNewBank  = ! empty($_SESSION['creating_new_bank']) && $selectedBank === '';
        $existingBanksLower = array_map(fn($b) => strtolower(pathinfo($b, PATHINFO_FILENAME)), $questionBanks);
        $existingBanksJson  = json_encode(array_values($existingBanksLower));

        $selectedCategory   = $resetFiltersOnBankSwitch ? 'All' : ($_GET['category'] ?? 'All');
        $selectedMarks      = $resetFiltersOnBankSwitch ? 'All' : ($_GET['marks'] ?? 'All');
        $selectedChapter    = $resetFiltersOnBankSwitch ? 'All' : ($_GET['chapter'] ?? 'All');
        $selectedDifficulty = $resetFiltersOnBankSwitch ? 'All' : ($_GET['difficulty'] ?? 'All');
        $searchQuery        = $resetFiltersOnBankSwitch ? '' : trim($_GET['search'] ?? '');

        $locateBankId         = null;
        $locateClearedFilters = false;
        if (! $resetFiltersOnBankSwitch && isset($_GET['locate_q']) && is_numeric($_GET['locate_q'])) {
            $candidateLocateId = (int) $_GET['locate_q'];
            if (isset($questions[$candidateLocateId])) {
                $locateBankId = $candidateLocateId;
                if (! matchesFilters($questions[$locateBankId], $selectedCategory, $selectedMarks, $selectedChapter, $selectedDifficulty, $searchQuery)) {
                    $selectedCategory     = 'All';
                    $selectedMarks        = 'All';
                    $selectedChapter      = 'All';
                    $selectedDifficulty   = 'All';
                    $searchQuery          = '';
                    $locateClearedFilters = true;
                }
            }
        }

        $categories   = array_values(array_unique(array_column($questions, 'Category')));
        $difficulties = array_values(array_filter(array_unique(array_column($questions, 'Difficulty'))));
        sort($categories, SORT_NATURAL | SORT_FLAG_CASE);
        sort($difficulties, SORT_NATURAL | SORT_FLAG_CASE);

        $marks = [];
        foreach ($questions as $q) {
            if ($selectedCategory === 'All' || $q['Category'] === $selectedCategory) {
                if (! in_array($q['Marks'], $marks, true)) {
                    $marks[] = $q['Marks'];
                }

            }
        }
        usort($marks, fn($a, $b) => (int) $a <=> (int) $b);

        $chapters = [];
        foreach ($questions as $q) {
            if (
                ($selectedCategory === 'All' || $q['Category'] === $selectedCategory) &&
                ($selectedMarks === 'All' || (string) $q['Marks'] === (string) $selectedMarks)
            ) {
                if (! in_array($q['Chapter'], $chapters, true)) {
                    $chapters[] = $q['Chapter'];
                }

            }
        }
        sort($chapters, SORT_NATURAL | SORT_FLAG_CASE);

        $filtered = [];
        foreach ($questions as $id => $q) {
            if (matchesFilters($q, $selectedCategory, $selectedMarks, $selectedChapter, $selectedDifficulty, $searchQuery)) {
                $filtered[$id] = $q;
            }
        }

        $perPage    = 10;
        $page       = $resetFiltersOnBankSwitch ? 1 : max(1, (int) ($_GET['page'] ?? 1));
        if ($locateBankId !== null) {
            $locatePos = array_search($locateBankId, array_keys($filtered), true);
            if ($locatePos !== false) {
                $page = (int) floor($locatePos / $perPage) + 1;
            }
            if ($locateClearedFilters && $message === '') {
                $locateQLabel = trim((string) ($questions[$locateBankId]['QNo'] ?? ''));
                $message      = 'Filters cleared to show Q.' . ($locateQLabel !== '' ? $locateQLabel : (string) ($locateBankId + 1)) . ' in Available Questions.';
                $messageType  = 'success';
            }
        }
        $total      = count($filtered);
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page       = min($page, $totalPages);
        $paginated  = array_slice($filtered, ($page - 1) * $perPage, $perPage, true);
        $basket     = $_SESSION['basket'];

        $baseUrl = "?bank=" . urlencode($selectedBank) .
        "&category=" . urlencode($selectedCategory) .
        "&marks=" . urlencode($selectedMarks) .
        "&chapter=" . urlencode($selectedChapter) .
        "&difficulty=" . urlencode($selectedDifficulty) .
        "&search=" . urlencode($searchQuery);
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Question Paper Generator</title>
<link rel="icon" type="image/svg+xml" href="favicon.svg">
<link rel="alternate icon" type="image/x-icon" href="favicon.ico">
<!-- CKEditor 5 Classic Build -->
<script src="https://cdn.ckeditor.com/ckeditor5/41.4.2/classic/ckeditor.js"></script>
<style>
body { font-family: Cambria, "Cambria Math", serif; font-size: 15px; margin: 15px; background: #f6f7f9; color: #222; }
h1 { font-size: 22px; color: #333; margin-top: 0; margin-bottom: 15px; }
h2 { font-size: 18px; color: #333; margin-top: 0; margin-bottom: 10px; }
h3 { font-size: 16px; color: #333; margin-top: 0; margin-bottom: 10px; }
.box { background: #fff; border: 1px solid #ddd; padding: 12px 15px; border-radius: 7px; box-shadow: 0 1px 3px rgba(0,0,0,0.04); }

/* --- DISTINCT DARKER SECTION THEMES --- */
.theme-userinfo { background: #e2e9f0; border-color: #a9bfd3; border-left: 5px solid #3f6792; }
.theme-password { background: #ebe6fb; border-color: #c4a7ee; border-left: 5px solid #6d28d9; }
.theme-admin    { background: #fbe4e7; border-color: #f2aeb9; border-left: 5px solid #be123c; }
.theme-import   { background: #dcecff; border-color: #93bff0; border-left: 5px solid #1565c0; }
.theme-select   { background: #d9f4eb; border-color: #83d8bf; border-left: 5px solid #087f73; }
.theme-saved    { background: #fff0c7; border-color: #f2cc69; border-left: 5px solid #b45309; }
.theme-create   { background: #fff200; border-color: #d6c900; border-left: 5px solid #a99f00; }
.theme-filter   { background: #eadcf5; border-color: #caa9e5; border-left: 5px solid #7b1fa2; }
.theme-basket   { background: #e0f0d9; border-color: #afd08f; border-left: 5px solid #27632a; }
.theme-preview  { background: #e0e6fb; border-color: #aab8ed; border-left: 5px solid #303f9f; }
.theme-create summary { color: #4d4600 !important; }
.theme-create input,
.theme-create select,
.theme-create textarea,
.theme-create .ck-editor__editable_inline { background: #fff !important; }

/* --- CKEDITOR & RICH TEXT QUESTION STYLING --- */
.ck-editor__editable_inline {
    min-height: 120px;
    font-family: Cambria, "Cambria Math", serif;
    font-size: 15px;
    background: #fff !important;
    color: #222;
}

.ck.ck-editor {
    margin-bottom: 10px;
    max-width: 100%;
}
.question-html-content {
    display: block;
}
.question-html-content p {
    margin: 0 0 6px 0;
}
.question-html-content p:last-child {
    margin-bottom: 0;
}
.question-html-content ul,
.question-html-content ol {
    margin: 4px 0 6px 20px;
    padding: 0;
}
.question-html-content table {
    border-collapse: collapse;
    margin: 6px 0;
    width: auto;
}
.question-html-content th,
.question-html-content td {
    border: 1px solid #bbb;
    padding: 4px 7px;
}

table { border-collapse: collapse; width: 100%; background: #fff; margin-top: 8px; font-size: 15px; }
th, td { border: 1px solid #d5d5d5; padding: 6px; vertical-align: top; } th { background: #eef1f5; }
select, input[type=file], input[type=text], input[type=number], textarea { font-family: Cambria, "Cambria Math", serif; padding: 5px; margin: 2px 6px 2px 0; font-size: 15px; box-sizing: border-box; background: #fff; }
button { font-family: Cambria, "Cambria Math", serif; padding: 5px 10px; cursor: pointer; border: 0; border-radius: 4px; font-weight: bold; font-size: 14px; }
.primary { background: #1976d2; color: #fff; } .success { background: #28a745; color: #fff; } .danger { background: #c62828; color: #fff; } .secondary { background: #666; color: #fff; } .edit { background: #ef9b22; color: #fff; } .print-preview-btn { background: #3949ab !important; color: #fff !important; } .print-preview-btn:hover { background: #303f9f !important; } .clear-basket-btn { background: #d84315 !important; color: #fff !important; } .clear-basket-btn:hover { background: #bf360c !important; }
.notice { padding: 10px; border-radius: 4px; margin-bottom: 15px; } .notice.success { background: #dff0d8; color: #245b25; } .notice.error { background: #f8d7da; color: #7a2020; }
.notice.flash-toast {
    position: fixed; top: 14px; left: 50%; transform: translateX(-50%);
    z-index: 10040; margin: 0; min-width: 260px; max-width: min(560px, calc(100vw - 24px));
    display: flex; align-items: center; justify-content: space-between; gap: 12px;
    padding: 11px 14px; border-radius: 8px; border-left: 5px solid currentColor;
    box-shadow: 0 8px 24px rgba(15, 23, 42, 0.2); font-weight: bold;
    transition: opacity 0.35s ease, transform 0.35s ease;
}
.notice.flash-toast.hiding { opacity: 0; transform: translate(-50%, -10px); pointer-events: none; }
.flash-toast-close {
    border: 0; background: transparent; color: inherit; font-size: 20px; line-height: 1;
    padding: 0 4px; cursor: pointer; opacity: 0.75; flex: 0 0 auto;
}
.flash-toast-close:hover { opacity: 1; }
.grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 10px; }
.stat { font-size: 15px; color: #555; margin-bottom: 8px; display: inline-block; }

/* Bulk action bars keep buttons right-aligned across desktop and smartphone */
.bulk-action-bar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 8px;
    margin: 8px 0;
}
.bulk-action-bar-end {
    display: flex;
    justify-content: flex-end;
    align-items: center;
    margin: 8px 0;
}
.bulk-action-btn {
    margin-left: auto !important;
    width: auto !important;
    flex: 0 0 auto !important;
}
.quick-search-wrap {
    position: relative;
    flex: 1 1 220px;
    max-width: 460px;
    min-width: 0;
}
#quick-search-input {
    width: 100%;
    margin: 0;
    padding: 6px 28px 6px 10px;
    border: 1px solid #cbd5e1;
    border-radius: 6px;
    font-size: 14px;
    background: #ffffff;
    box-sizing: border-box;
    transition: border-color 0.15s ease, box-shadow 0.15s ease;
}
#quick-search-input:focus {
    outline: none;
    border-color: #1976d2;
    box-shadow: 0 0 0 2px rgba(25, 118, 210, 0.15);
}
.quick-search-clear {
    position: absolute;
    right: 6px;
    top: 50%;
    transform: translateY(-50%);
    background: transparent;
    border: 0;
    color: #64748b;
    font-size: 18px;
    line-height: 1;
    padding: 2px 5px;
    cursor: pointer;
    width: auto;
}
.quick-search-clear:hover {
    color: #0f172a;
}
.available-stat-subtext {
    font-size: 12.5px;
    font-weight: normal;
    color: #475569;
    margin: 2px 0 0;
    display: block;
}

/* Collapsible & Editable Basket Section Header Styles */
.basket-section-header th {
    background: #e3f0de;
    padding: 7px 10px;
    cursor: pointer;
    user-select: none;
    transition: background-color 0.15s ease;
    border-top: 2px solid #b7dca8;
}
.basket-section-header:hover th {
    background: #d6e9cf;
}
.sec-header-bar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    flex-wrap: wrap;
}
.sec-header-left {
    display: flex;
    align-items: center;
    gap: 8px;
    flex: 1 1 420px;
    flex-wrap: wrap;
    min-width: 0;
}
.sec-toggle-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 24px;
    height: 24px;
    border-radius: 4px;
    background: #2e7d32;
    color: #fff;
    font-size: 13px;
    font-weight: bold;
    flex-shrink: 0;
}
.sec-order-badge {
    display: inline-flex;
    align-items: center;
    background: #fff;
    border: 1px solid #9ec590;
    border-radius: 4px;
    padding: 1px 5px;
    font-size: 13px;
    color: #333;
    flex-shrink: 0;
}
.sec-order-input {
    display: none !important;
}
.sec-sort-controls {
    display: inline-flex;
    align-items: center;
    gap: 2px;
    flex-shrink: 0;
}
.sec-sort-btn {
    width: 24px;
    height: 24px;
    padding: 0 !important;
    margin: 0 !important;
    border: 1px solid #8aa987 !important;
    border-radius: 4px !important;
    background: #f3f8f1 !important;
    color: #245b2b !important;
    font-size: 11px !important;
    font-weight: bold;
    line-height: 22px;
    cursor: pointer;
}
.sec-sort-btn:hover {
    background: #dcefd9 !important;
}
.sec-sort-btn:disabled {
    opacity: .35;
    cursor: not-allowed;
}
.sec-heading-input {
    flex: 1 1 220px;
    min-width: 150px;
    font-weight: bold;
    font-size: 14px !important;
    padding: 4px 8px !important;
    margin: 0 !important;
    border: 1px solid #9ec590;
    border-radius: 4px;
    background: #fff;
    color: #1b4d20;
}
.sec-heading-input:focus, .sec-order-badge:focus-within {
    border-color: #1976d2;
    box-shadow: 0 0 0 2px rgba(25, 118, 210, 0.18);
    outline: none;
}
.sec-meta-info {
    font-weight: normal;
    font-size: 13px;
    color: #38573a;
    white-space: nowrap;
}
.sec-save-status {
    font-size: 12px;
    font-weight: bold;
    color: #1b5e20;
    background: #c8e6c9;
    padding: 2px 7px;
    border-radius: 10px;
    opacity: 0;
    transition: opacity 0.25s ease;
    pointer-events: none;
}
.sec-save-status.visible {
    opacity: 1;
}
.sec-collapse-controls {
    display: inline-flex;
    gap: 6px;
    align-items: center;
}
.sec-collapse-btn {
    background: #e8eef5;
    color: #2c4a6f;
    border: 1px solid #b8c7dc;
    padding: 3px 9px;
    font-size: 13px;
    border-radius: 4px;
    cursor: pointer;
    font-weight: bold;
}
.sec-collapse-btn:hover {
    background: #d8e3f0;
}

.pagination { margin-top: 15px; }
.pagination a, .pagination span { display: inline-block; padding: 5px 12px; border: 1px solid #ccc; background: #fff; text-decoration: none; color: #333; margin: 2px; border-radius: 3px; font-size: 14px; }
.pagination a:hover { background: #eef1f5; }
.pagination span.disabled { color: #aaa; background: #f9f9f9; border-color: #ddd; cursor: not-allowed; }
.pagination span.page-info { background: #eef1f5; font-weight: bold; border-color: #ccc; }

.small { font-size: 13px; color: #666; } .badge { display: inline-block; padding: 2px 6px; border-radius: 10px; background: #eee; font-size: 13px; font-family: system-ui, sans-serif; }

.top-row { display: flex; flex-wrap: wrap; gap: 12px; margin-bottom: 15px; }
.top-row .box { margin-bottom: 0; flex: 1 1 200px; }
.top-row .box-large { flex: 2 1 350px; }

.filter-group label { display: block; font-size: 14px; font-weight: bold; color: #555; margin-bottom: 3px; }
.filter-group select { width: 100%; margin: 0; }

input[type=checkbox] { transform: scale(1.2); cursor: pointer; margin: 0; }

.highlight-row,
tr.highlight-row > td { animation: highlightFade 2.5s ease-out; }
@keyframes highlightFade {
    0% { background-color: #fde047; }
    35% { background-color: #fef08a; }
    100% { background-color: transparent; }
}

.footer { text-align: center; margin-top: 30px; padding: 15px 0; border-top: 1px solid #ddd; font-size: 13px; color: #666; }

/* Doc Preview Box Styles */
.doc-preview-container { background: #dfe5f2; padding: 20px; border-radius: 7px; border: 1px solid #b8c2db; overflow: visible; position: relative; touch-action: auto; }
.doc-preview-page { --doc-preview-page-width: 794px; background: #fff; box-sizing: border-box; width: var(--doc-preview-page-width); min-width: var(--doc-preview-page-width); min-height: 1123px; margin: 0 auto; padding: 48px 57px; box-shadow: 0 4px 10px rgba(0,0,0,0.1); font-family: Cambria, "Cambria Math", serif; line-height: 1.3; color: #000; position: relative; z-index: 2; text-align: left; }
.doc-preview-header { text-align: center; margin-bottom: 20px; }
.doc-preview-school { font-size: 20px; font-weight: bold; }
.doc-preview-title { font-size: 18px; font-weight: bold; margin-top: 6px; }
.doc-preview-subtitle { font-size: 14px; font-style: italic; margin-top: 4px; }
.doc-preview-meta { text-align: center; font-weight: bold; font-size: 13px; margin-bottom: 20px; }
.document-meta-fields { grid-column: 1 / -1; display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 10px; }
.document-meta-fields label { display:block; font-weight:bold; margin-bottom:4px; }
.document-meta-fields input { width:100%; box-sizing:border-box; }
.document-meta-preview { display:grid; grid-template-columns:1fr 1fr 1fr; gap:0; text-align:initial; align-items:center; width:100%; white-space:nowrap; }
.document-meta-preview span:nth-child(1) { text-align:left; }
.document-meta-preview span:nth-child(2) { text-align:center; }
.document-meta-preview span:nth-child(3) { text-align:right; }
.doc-preview-category { font-weight: bold; font-size: 14px; margin: 15px 0 8px 0; text-align: left; }

/* Left-justified question text and options */
.doc-preview-q { display: flex; gap: 0; margin-bottom: 6px; text-align: left; font-size: 10pt; }
.doc-preview-qno { font-weight: normal; flex: 0 0 32px; }
.doc-preview-text { flex-grow: 1; text-align: left; }
.doc-preview-options { margin-top: 4px; margin-bottom: 2px; font-size: 9pt; width: 100%; text-align: left; }
.doc-preview-option-row-1 { display: flex; gap: 10px; }
.doc-preview-option-row-1 span { flex: 1; }
.doc-preview-option-row-2 { display: flex; flex-wrap: wrap; gap: 2px 0; }
.doc-preview-option-row-2 span { flex: 0 0 50%; box-sizing: border-box; padding-right: 10px; }

/* Modal overlay styling */
.modal-overlay { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); z-index: 10020; justify-content: center; align-items: center; }
.modal-content { background: #fff; padding: 20px; border-radius: 8px; width: 400px; max-width: 90%; box-shadow: 0 4px 15px rgba(0,0,0,0.2); }

/* Loading hourglass overlay */
.loading-overlay {
    display: none; position: fixed; inset: 0; background: rgba(15, 23, 42, 0.45);
    z-index: 10050; justify-content: center; align-items: center;
    backdrop-filter: blur(2px);
}
.loading-overlay.open { display: flex; }
.loading-box {
    background: #fff; padding: 24px 32px; border-radius: 10px;
    box-shadow: 0 12px 35px rgba(0, 0, 0, 0.25); text-align: center;
    min-width: 240px; max-width: 90%;
}
.loading-hourglass {
    display: inline-block; font-size: 38px; line-height: 1; margin-bottom: 10px;
    animation: hourglassFlip 1.4s ease-in-out infinite;
}
@keyframes hourglassFlip {
    0%, 40% { transform: rotate(0deg); }
    50%, 90% { transform: rotate(180deg); }
    100% { transform: rotate(360deg); }
}

/* FEATURE 4: Print-Ready Browser CSS */
@media print {
    body { background: #fff; margin: 0; padding: 0; }
    body * { visibility: hidden; }
    .doc-preview-container, .doc-preview-container * { visibility: visible; }
    .doc-preview-container { position: absolute; left: 0; top: 0; width: 100%; max-height: none; background: transparent; padding: 0; border: none; overflow: visible; }
    .doc-preview-page { padding: 0; box-shadow: none; max-width: 100%; min-width: 0; width: 100%; margin: 0; text-align: left; zoom: 1 !important; }
    .doc-preview-q, .doc-preview-text, .doc-preview-options, .doc-preview-category { text-align: left !important; }
}

/* Keep question selection and action controls aligned to the top of each row. */
.question-list-row,
.available-question-row,
.basket-question-row {
    display: flex;
    align-items: flex-start !important;
}

.question-list-row > .question-checkbox,
.available-question-row > .question-checkbox,
.basket-question-row > .question-checkbox {
    align-self: flex-start !important;
    margin-top: 2px;
}

.question-list-row .question-actions,
.available-question-row .question-actions,
.basket-question-row .question-actions {
    align-self: flex-start !important;
    margin-top: 0;
}


/* Top-align checkbox and action cells in both question sections. */
#available-questions-table td:first-child,
#available-questions-table td:last-child,
#selected-questions-table td:first-child,
#selected-questions-table td:last-child {
    vertical-align: top !important;
}

/* Alternate row shading makes individual available questions easier to scan. */
#available-questions-table > tbody > tr:nth-child(even):not(.highlight-row) > td {
    background: #f7f9fc !important;
}
#available-questions-table > tbody > tr:nth-child(odd):not(.highlight-row) > td {
    background: #ffffff !important;
}
#available-questions-table > tbody > tr:first-child > th {
    background: #eeeeee !important;
}

/* Keep the actual checkbox and action button at the top edge of their cell. */
#available-questions-table td:first-child input[type="checkbox"],
#available-questions-table td:last-child button,
#selected-questions-table td:first-child input[type="checkbox"],
#selected-questions-table td:last-child button {
    vertical-align: top !important;
    margin-top: 2px;
}

#available-questions-table td:first-child form,
#available-questions-table td:last-child form,
#selected-questions-table td:first-child form,
#selected-questions-table td:last-child form {
    margin: 0;
    padding: 0;
}


/* Administrator teacher edit modal */
.teacher-modal-overlay {
    display:none; position:fixed; inset:0; background:rgba(0,0,0,.45);
    z-index:10000; align-items:center; justify-content:center; padding:20px; box-sizing:border-box;
}
.teacher-modal-overlay.teacher-modal-top { z-index:10010; }
.teacher-modal-overlay.open { display:flex; }
.teacher-modal {
    background:#fff; width:100%; max-width:560px; border-radius:10px;
    box-shadow:0 12px 40px rgba(0,0,0,.28); padding:22px; box-sizing:border-box;
}
.teacher-modal.teacher-modal-wide { max-width:840px; max-height:90vh; overflow-y:auto; }
.teacher-modal-header { display:flex; align-items:center; justify-content:space-between; gap:12px; margin-bottom:15px; }
.teacher-modal-header h3 { margin:0; }
.teacher-modal-close { border:0; background:transparent; font-size:26px; cursor:pointer; line-height:1; padding:2px 7px; }
.teacher-modal-grid { display:grid; grid-template-columns:1fr 1fr; gap:12px; }
.teacher-modal-grid .full { grid-column:1 / -1; }
.teacher-modal-grid label { display:block; font-weight:bold; margin-bottom:5px; }
.teacher-modal-grid input { width:100%; box-sizing:border-box; }
.teacher-modal-actions { display:flex; justify-content:flex-end; gap:8px; margin-top:18px; }
@media (max-width:600px) { .teacher-modal-grid { grid-template-columns:1fr; } .teacher-modal-grid .full { grid-column:auto; } }

/* Compact mobile-app-style header menu */
.app-header-bar { display:flex; justify-content:space-between; align-items:center; gap:12px; padding-bottom:12px; margin-bottom:16px; border-bottom:2px solid #cbd5e1; }
.app-brand { display:flex; align-items:center; gap:10px; min-width:0; }
.app-header-controls { display:flex; align-items:center; gap:10px; flex:0 0 auto; max-width:100%; }
.app-user-badge { font-size:14px; font-weight:bold; color:#334155; background:#e2e8f0; padding:6px 10px; border-radius:6px; white-space:nowrap; max-width:100%; overflow:hidden; text-overflow:ellipsis; box-sizing:border-box; }
.app-logo {
    display:inline-flex; align-items:center; justify-content:center;
    width:38px; height:38px; flex:0 0 auto; border-radius:9px;
    background:linear-gradient(135deg, #1976d2, #0f172a);
    color:#fff; font-family:system-ui, -apple-system, sans-serif;
    font-weight:800; font-size:13px; letter-spacing:0.6px;
    box-shadow:0 2px 6px rgba(15, 23, 42, 0.22);
    user-select:none;
}
.app-logo:hover { opacity:0.95; }

/* Outstanding Basket Summary (Blueprint) card */
.blueprint-card {
    background: linear-gradient(180deg, #ffffff 0%, #f5fbf4 100%);
    border: 1px solid #b8d8b2;
    border-left: 5px solid #1b5e20;
    border-radius: 10px;
    padding: 14px 16px;
    margin-bottom: 16px;
    box-shadow: 0 3px 12px rgba(27, 94, 32, 0.08);
}
.blueprint-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 10px;
    margin-bottom: 12px;
}
.blueprint-title {
    margin: 0;
    font-size: 17px;
    font-weight: bold;
    color: #144519;
    display: flex;
    align-items: center;
    gap: 8px;
}
.blueprint-title-link {
    color: inherit;
    text-decoration: none;
    display: inline-flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
}
.blueprint-title-link:hover {
    text-decoration: underline;
    color: #0f3d14;
}
.blueprint-jump-hint {
    font-size: 12px;
    font-weight: bold;
    color: #1b5e20;
    background: #e8f5e9;
    border: 1px solid #b8d8b2;
    border-radius: 999px;
    padding: 2px 8px;
    text-decoration: none !important;
}
.q-bank-jump-link {
    display: inline-flex;
    align-items: center;
    gap: 3px;
    background: #eef2ff;
    color: #1e40af;
    border: 1px solid #bfdbfe;
    font-weight: bold;
    text-decoration: none;
    cursor: pointer;
    transition: background 0.15s ease, border-color 0.15s ease, color 0.15s ease;
}
.q-bank-jump-link:hover {
    background: #dbeafe;
    border-color: #60a5fa;
    color: #1e3a8a;
    text-decoration: underline;
}
.blueprint-kpis {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
}
.blueprint-kpi {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    background: #ffffff;
    border: 1px solid #c5dec0;
    border-radius: 999px;
    padding: 4px 11px;
    font-size: 13px;
    color: #2f4f32;
    box-shadow: 0 1px 2px rgba(0, 0, 0, 0.04);
}
.blueprint-kpi strong {
    color: #14532d;
    font-size: 14px;
}
.blueprint-kpi.kpi-accent {
    background: #1b5e20;
    border-color: #1b5e20;
    color: #e8f5e9;
}
.blueprint-kpi.kpi-accent strong {
    color: #ffffff;
}
.blueprint-table-wrap {
    overflow-x: auto;
    border: 1px solid #c5dec0;
    border-radius: 8px;
    background: #fff;
}
.blueprint-table {
    width: 100%;
    border-collapse: collapse;
    margin: 0;
    font-size: 14px;
}
.blueprint-table th,
.blueprint-table td {
    border: 0;
    border-bottom: 1px solid #e6f0e4;
    border-right: 1px solid #eef5ec;
    padding: 8px 10px;
    vertical-align: middle;
}
.blueprint-table th:last-child,
.blueprint-table td:last-child {
    border-right: 0;
}
.blueprint-table thead th {
    background: #e8f5e9;
    color: #144519;
    font-weight: bold;
    font-size: 13px;
    text-transform: uppercase;
    letter-spacing: 0.3px;
    border-bottom: 2px solid #b8d8b2;
}
.blueprint-table thead th.bp-total-col {
    background: #d7ecd5;
    color: #0f3d14;
}
.blueprint-table tbody tr:nth-child(even) {
    background: #f9fcf8;
}
.blueprint-table tbody tr:hover {
    background: #eef8ed;
}
.bp-count-pill {
    display: inline-block;
    min-width: 24px;
    padding: 2px 7px;
    border-radius: 999px;
    background: #e3f2fd;
    color: #0d47a1;
    font-weight: bold;
    font-size: 13px;
}
button.bp-count-pill.bp-count-link {
    border: 1px solid #93c5fd;
    font-family: inherit;
    line-height: 1.2;
    cursor: pointer;
    transition: background 0.15s ease, border-color 0.15s ease, transform 0.1s ease;
}
button.bp-count-pill.bp-count-link:hover {
    background: #bbdefb;
    border-color: #1976d2;
    transform: translateY(-1px);
}
button.bp-inline-link {
    background: transparent;
    border: 1px solid transparent;
    padding: 2px 7px;
    border-radius: 6px;
    font: inherit;
    font-weight: bold;
    color: inherit;
    cursor: pointer;
    line-height: 1.2;
    transition: background 0.15s ease, border-color 0.15s ease;
}
button.bp-inline-link:hover {
    background: rgba(27, 94, 32, 0.12);
    border-color: #81c784;
    text-decoration: underline;
}
.bp-grand-accent button.bp-inline-link:hover {
    background: rgba(255, 255, 255, 0.18);
    border-color: rgba(255, 255, 255, 0.55);
}
.bp-zero {
    color: #cbd5e1;
    font-weight: normal;
}
.bp-weight-cell {
    min-width: 96px;
}
.bp-weight-bar {
    height: 4px;
    background: #e2f0df;
    border-radius: 999px;
    overflow: hidden;
    margin-top: 4px;
}
.bp-weight-fill {
    height: 100%;
    background: linear-gradient(90deg, #2e7d32, #66bb6a);
    border-radius: 999px;
}
.blueprint-table tfoot td {
    background: #edf7ec;
    border-top: 2px solid #9ec996;
    border-bottom: 0;
    font-weight: bold;
    color: #144519;
}
.blueprint-table tfoot td.bp-grand-accent {
    background: #1b5e20;
    color: #ffffff;
}
.app-menu-wrap { position:relative; flex:0 0 auto; }
.app-menu-btn {
    display:inline-flex; align-items:center; justify-content:center;
    width:40px; height:38px; padding:0; border-radius:8px;
    background:#1e293b; color:#fff; border:1px solid #334155;
    box-shadow:0 1px 3px rgba(0,0,0,0.12);
}
.app-menu-btn:hover { background:#334155; }
.app-menu-dropdown {
    display:none; position:absolute; right:0; top:calc(100% + 6px);
    min-width:240px; background:#fff; border:1px solid #cbd5e1;
    border-radius:10px; box-shadow:0 10px 28px rgba(15,23,42,0.18);
    padding:6px; z-index:9500;
}
.app-menu-dropdown.open { display:block; }
.app-menu-item {
    display:flex; align-items:center; gap:10px; width:100%; box-sizing:border-box;
    padding:10px 12px; border-radius:7px; text-decoration:none;
    color:#1e293b; font-weight:bold; font-size:14px; font-family:Cambria, "Cambria Math", serif;
}
.app-menu-item:hover { background:#f1f5f9; }
.app-menu-item.danger-item { color:#c62828; }
.app-menu-item.danger-item:hover { background:#fef2f2; }
.app-menu-divider { height:1px; background:#e2e8f0; margin:5px 4px; }

/* Dynamic XLSX value suggestions for Question forms */
.qb-autocomplete-wrap {
    position: relative;
    width: 100%;
}
.qb-autocomplete-wrap > input {
    width: 100% !important;
    box-sizing: border-box;
}
.qb-autocomplete-list {
    position: absolute;
    left: 0;
    right: 0;
    top: calc(100% + 2px);
    z-index: 10050;
    display: none;
    max-height: 220px;
    overflow-y: auto;
    background: #fff;
    border: 1px solid #94a3b8;
    border-radius: 4px;
    box-shadow: 0 5px 14px rgba(0,0,0,.16);
    box-sizing: border-box;
}
.qb-autocomplete-item {
    padding: 8px 10px;
    cursor: pointer;
    font-size: 14px;
    line-height: 1.25;
    color: #1f2937;
    border-bottom: 1px solid #eef2f7;
    background: #fff;
    word-break: break-word;
}
.qb-autocomplete-item:last-child {
    border-bottom: 0;
}
.qb-autocomplete-item:hover,
.qb-autocomplete-item.active {
    background: #e0f2fe;
    color: #0c4a6e;
}
.qb-autocomplete-empty {
    padding: 8px 10px;
    color: #64748b;
    font-size: 13px;
    background: #f8fafc;
}
.welcome-hub {
    max-width: 920px;
    margin: 18px auto 24px;
    padding: 24px 26px;
    background: linear-gradient(180deg, #ffffff 0%, #f8fafc 100%);
    border: 1px solid #cbd5e1;
    border-top: 4px solid #1976d2;
    border-radius: 12px;
    box-shadow: 0 8px 24px rgba(15, 23, 42, 0.06);
    box-sizing: border-box;
}
.welcome-hub-top {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 16px;
    flex-wrap: wrap;
}
.welcome-hub-title {
    margin: 0 0 6px;
    font-size: 22px;
    color: #0f172a;
}
.welcome-hub-subtitle {
    margin: 0;
    color: #475569;
    font-size: 15px;
    line-height: 1.45;
}
.welcome-menu-cta {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 9px 16px;
    border-radius: 8px;
    background: #1e293b;
    color: #ffffff;
    border: 1px solid #334155;
    font-size: 14px;
    font-weight: bold;
    cursor: pointer;
    box-shadow: 0 2px 6px rgba(15, 23, 42, 0.14);
    transition: background 0.15s ease, transform 0.1s ease;
    white-space: nowrap;
}
.welcome-menu-cta:hover {
    background: #334155;
    transform: translateY(-1px);
}
.welcome-stats {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-top: 14px;
}
.welcome-stat-pill {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 4px 12px;
    border-radius: 999px;
    background: #eef2ff;
    border: 1px solid #c7d2fe;
    color: #1e3a8a;
    font-size: 13px;
}
.welcome-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
    gap: 14px;
    margin-top: 20px;
}
.welcome-action-card {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    text-align: left;
    gap: 6px;
    padding: 16px 18px;
    background: #ffffff;
    border: 1px solid #cbd5e1;
    border-radius: 10px;
    color: #0f172a;
    text-decoration: none;
    cursor: pointer;
    box-shadow: 0 2px 6px rgba(15, 23, 42, 0.04);
    transition: border-color 0.15s ease, box-shadow 0.15s ease, transform 0.12s ease, background 0.15s ease;
    box-sizing: border-box;
}
.welcome-action-card:hover {
    border-color: #1976d2;
    background: #f8fbff;
    box-shadow: 0 6px 16px rgba(25, 118, 210, 0.12);
    transform: translateY(-2px);
}
.welcome-action-card.primary-card {
    border-left: 4px solid #1976d2;
    background: linear-gradient(180deg, #ffffff 0%, #f0f7ff 100%);
}
.welcome-action-icon {
    font-size: 22px;
    line-height: 1;
}
.welcome-action-heading {
    font-size: 16px;
    font-weight: bold;
    color: #0f172a;
    display: flex;
    align-items: center;
    justify-content: space-between;
    width: 100%;
    gap: 8px;
}
.welcome-action-arrow {
    color: #1976d2;
    font-size: 15px;
}
.welcome-action-desc {
    font-size: 13.5px;
    font-weight: normal;
    color: #475569;
    line-height: 1.4;
}
.welcome-quick-links {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    margin-top: 18px;
    padding-top: 14px;
    border-top: 1px solid #e2e8f0;
}
.welcome-quick-link {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 6px 12px;
    border-radius: 7px;
    background: #f1f5f9;
    border: 1px solid #cbd5e1;
    color: #1e293b;
    text-decoration: none;
    font-size: 13.5px;
    font-weight: bold;
}
.welcome-quick-link:hover {
    background: #e2e8f0;
}
.available-qb-label {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    font-size: 14px;
    font-weight: bold;
    color: #334155;
    min-width: 0;
    max-width: 100%;
}
.available-qb-name {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.available-qb-count {
    flex-shrink: 0;
    white-space: nowrap;
}
.table-responsive { display: block; width: 100%; overflow-x: auto; -webkit-overflow-scrolling: touch; border: 1px solid #ddd; border-radius: 4px; margin-bottom: 8px; box-sizing: border-box; background: #fff; }

/* --- SMARTPHONE RESPONSIVE OVERRIDES --- */
@media (max-width: 768px) {
    body { margin: 8px; font-size: 14px; overflow-x: hidden; }
    .box { padding: 10px; box-sizing: border-box; max-width: 100%; }
    .app-header-bar { flex-wrap: wrap; gap: 8px; }
    .app-brand { flex: 1 1 auto; min-width: 0; }
    .app-header-bar h1 { font-size: 18px; line-height: 1.2; }
    .app-header-controls { gap: 8px; margin-left: auto; min-width: 0; }
    .app-user-badge { font-size: 13px; padding: 5px 8px; max-width: calc(100vw - 88px); }
    .welcome-hub { padding: 15px; margin: 10px auto 16px; }
    .welcome-hub-title { font-size: 19px; }
    .welcome-grid { grid-template-columns: 1fr; }
    .welcome-menu-cta { width: 100%; justify-content: center; }
    .available-qb-label { font-size: 12.5px; }
    .top-row { flex-direction: column; }
    .top-row .box { flex: 1 1 100%; }
    .grid { grid-template-columns: 1fr !important; }
    .document-meta-fields { grid-template-columns: 1fr !important; }
    .document-meta-preview { grid-template-columns: 1fr 1fr 1fr; gap: 0; white-space: nowrap; }
    .document-meta-preview span:nth-child(1) { text-align: left; }
    .document-meta-preview span:nth-child(2) { text-align: center; }
    .document-meta-preview span:nth-child(3) { text-align: right; }
    .doc-preview-container { padding: 10px; }
    .teacher-modal-overlay { padding: 10px; }
    .modal-content, .teacher-modal { width: 95%; padding: 15px; }
    .teacher-modal.teacher-modal-wide { max-height: 92vh; }
    .teacher-modal-grid { grid-template-columns: 1fr; }
    #modal_edit_options_grid { grid-template-columns: 1fr !important; }
    div[style*="flex-wrap:wrap"] > button:not(.bulk-action-btn):not(.sec-collapse-btn) { width: 100%; flex: 1 1 100%; }

    /* Keep Add Selected and Remove Selected buttons right-aligned on smartphones */
    .bulk-action-bar,
    .bulk-action-bar-end {
        display: flex !important;
        flex-direction: row !important;
        justify-content: space-between !important;
        align-items: center !important;
        width: 100%;
    }
    .bulk-action-bar .stat {
        margin-right: auto !important;
    }
    .quick-search-wrap {
        flex: 1 1 auto;
        max-width: none;
        min-width: 0;
    }
    #quick-search-input {
        font-size: 13.5px;
        padding: 5px 26px 5px 8px;
    }
    .bulk-action-btn {
        margin-left: auto !important;
        width: auto !important;
        flex: 0 0 auto !important;
    }

    /* Prevent inputs and selects from exceeding screen width */
    select, input[type=file], input[type=text], input[type=number], input[type=password], textarea {
        max-width: 100%;
        min-width: 0;
        margin-right: 0;
        box-sizing: border-box;
    }

    .sec-heading-input {
        flex: 1 1 100% !important;
        width: 100% !important;
    }
    .sec-meta-info {
        white-space: nowrap;
        flex-shrink: 0;
    }

    /* Keep Selected & Available Questions tables and edit fields inside mobile screen */
    #selected-questions-table,
    #available-questions-table {
        table-layout: fixed !important;
        width: 100% !important;
    }
    #selected-questions-table th:last-child,
    #selected-questions-table td:last-child,
    #available-questions-table th:last-child,
    #available-questions-table td:last-child {
        width: 56px !important;
    }
    #selected-questions-table td,
    #selected-questions-table th,
    #available-questions-table td,
    #available-questions-table th {
        word-wrap: break-word;
        overflow-wrap: anywhere;
        min-width: 0;
    }

    /* Stack Option A/B/C/D edit fields into 1 column on mobile */
    #selected-questions-table form div[style*="grid-template-columns"],
    #available-questions-table form div[style*="grid-template-columns"] {
        grid-template-columns: 1fr !important;
    }
    #selected-questions-table td input[type="text"],
    #selected-questions-table td textarea,
    #available-questions-table td input[type="text"],
    #available-questions-table td textarea {
        width: 100% !important;
        max-width: 100% !important;
        min-width: 0 !important;
        margin-right: 0 !important;
    }
}
</style>
<script>
    const existingFiles = <?php echo $existingFileNamesJson ?? '{}' ?>;
    const existingBanks = <?php echo $existingBanksJson ?? '[]' ?>;
    const isCreatingNewBank = <?php echo $isCreatingNewBank ? 'true' : 'false' ?>;
    const activeBankName = <?php echo json_encode((string) $selectedBank) ?>;
    const canEditBasketQuestions = <?php echo canEditBasketQuestions() ? 'true' : 'false' ?>;
    const currentDate = "<?php echo date('Y-m-d') ?>";
    const newQuestionAutocompleteRows = <?php echo json_encode($newQuestionAutocompleteRows, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;

    function swapAvailableQuestionsDom(doc) {
        if (!doc) return false;
        const newSection = doc.getElementById('available-questions-section');
        const curSection = document.getElementById('available-questions-section');
        const newTable = doc.getElementById('available-questions-table');
        const curTable = document.getElementById('available-questions-table');
        const newPagination = doc.getElementById('available-questions-pagination');
        const curPagination = document.getElementById('available-questions-pagination');
        if (!newTable || !curTable) return false;

        if (newSection && curSection) curSection.innerHTML = newSection.innerHTML;
        curTable.innerHTML = newTable.innerHTML;
        if (newPagination && curPagination) curPagination.innerHTML = newPagination.innerHTML;
        return true;
    }

    function flashHighlightRow(row) {
        if (!row) return;
        if (row._highlightTimer) {
            clearTimeout(row._highlightTimer);
        }
        row.classList.remove('highlight-row');
        void row.offsetWidth;
        row.classList.add('highlight-row');
        row._highlightTimer = setTimeout(() => {
            row.classList.remove('highlight-row');
        }, 2550);
    }

    function highlightAndScrollToBankRow(bankId) {
        const row = document.getElementById('bank-row-' + bankId);
        if (!row) return false;
        flashHighlightRow(row);
        row.scrollIntoView({ behavior: 'smooth', block: 'center' });
        return true;
    }

    function jumpToBasketFromBlueprint(buttonEl) {
        if (!buttonEl) return;
        let rowIds = [];
        let sectionHashes = [];
        try {
            rowIds = JSON.parse(buttonEl.dataset.ids || '[]');
            sectionHashes = JSON.parse(buttonEl.dataset.hashes || '[]');
        } catch (e) {
            return;
        }
        if (!Array.isArray(rowIds) || rowIds.length === 0) return;

        if (Array.isArray(sectionHashes) && typeof setBasketSectionState === 'function') {
            sectionHashes.forEach(hash => setBasketSectionState(hash, true, true));
        }

        let focusIndex = 0;
        if (rowIds.length > 1) {
            const prevIdx = parseInt(buttonEl.dataset.bpCycleIdx ?? '-1', 10);
            focusIndex = (prevIdx + 1) % rowIds.length;
            buttonEl.dataset.bpCycleIdx = String(focusIndex);
        }

        rowIds.forEach(id => {
            flashHighlightRow(document.getElementById('basket-row-' + id));
        });

        const focusRow = document.getElementById('basket-row-' + rowIds[focusIndex])
            || document.getElementById('basket-row-' + rowIds[0]);
        if (focusRow) {
            focusRow.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
    }

    function jumpToBankQuestion(bankId) {
        if (highlightAndScrollToBankRow(bankId)) {
            return;
        }

        const url = new URL(window.location.href);
        if (activeBankName !== '') {
            url.searchParams.set('bank', activeBankName);
        }
        url.searchParams.set('keep_basket', '1');
        url.searchParams.set('locate_q', String(bankId));

        const table = document.getElementById('available-questions-table');
        if (table) table.style.opacity = '0.5';

        fetch(url.toString())
            .then(r => {
                if (!r.ok) throw new Error('HTTP ' + r.status);
                return r.text();
            })
            .then(html => {
                const parser = new DOMParser();
                const doc = parser.parseFromString(html, 'text/html');

                const newTable = doc.getElementById('available-questions-table');
                const curTable = document.getElementById('available-questions-table');
                if (!newTable || !curTable) {
                    window.location.href = url.toString();
                    return;
                }

                swapAvailableQuestionsDom(doc);

                const filtersCleared = newTable.dataset.filtersCleared === '1';
                const resolvedPage = newTable.dataset.resolvedPage || '1';

                if (filtersCleared) {
                    const quickInput = document.getElementById('quick-search-input');
                    const quickClear = document.getElementById('quick-search-clear');
                    if (quickInput) quickInput.value = '';
                    if (quickClear) quickClear.style.display = 'none';
                    const filterForm = document.getElementById('filter-form');
                    const newFilterForm = doc.getElementById('filter-form');
                    if (filterForm) {
                        const searchEl = filterForm.querySelector('[name="search"]');
                        if (searchEl) searchEl.value = '';
                        ['category', 'marks', 'chapter', 'difficulty'].forEach(field => {
                            const sel = filterForm.querySelector('[name="' + field + '"]');
                            const newSel = newFilterForm ? newFilterForm.querySelector('[name="' + field + '"]') : null;
                            if (sel) {
                                if (newSel) sel.innerHTML = newSel.innerHTML;
                                sel.value = 'All';
                            }
                        });
                    }
                    const newToast = doc.getElementById('flashToast');
                    if (newToast) {
                        const oldToast = document.getElementById('flashToast');
                        if (oldToast && oldToast.parentNode) oldToast.parentNode.removeChild(oldToast);
                        document.body.appendChild(newToast);
                        setTimeout(dismissFlashToast, 3500);
                    }
                    url.searchParams.set('category', 'All');
                    url.searchParams.set('marks', 'All');
                    url.searchParams.set('chapter', 'All');
                    url.searchParams.set('difficulty', 'All');
                    url.searchParams.set('search', '');
                }

                url.searchParams.set('page', resolvedPage);
                url.searchParams.delete('locate_q');
                window.history.replaceState({}, '', url.toString());

                if (typeof initCkEditors === 'function') {
                    initCkEditors();
                }
                curTable.style.opacity = '1';
                requestAnimationFrame(() => {
                    highlightAndScrollToBankRow(bankId);
                });
            })
            .catch(() => {
                window.location.href = url.toString();
            });
    }

    function openSelectBankModal() {
        const modal = document.getElementById('selectBankModal');
        if (!modal) return;
        modal.classList.add('open');
        const sel = document.getElementById('bank-select');
        if (sel) setTimeout(() => sel.focus(), 50);
    }

    function closeSelectBankModal() {
        const modal = document.getElementById('selectBankModal');
        if (!modal) return;
        modal.classList.remove('open');
    }

    function openLoadPaperModal() {
        const modal = document.getElementById('loadPaperModal');
        if (!modal) return;
        modal.classList.add('open');
        const sel = document.getElementById('saved-paper-select');
        if (sel) setTimeout(() => sel.focus(), 50);
    }

    function closeLoadPaperModal() {
        const modal = document.getElementById('loadPaperModal');
        if (!modal) return;
        modal.classList.remove('open');
    }

    function openChangePassword() {
        const modal = document.getElementById('changePasswordModal');
        if (!modal) return;
        modal.classList.add('open');
        const currentInput = modal.querySelector('input[name="current_password"]');
        if (currentInput) setTimeout(() => currentInput.focus(), 50);
    }

    function closeChangePassword() {
        const modal = document.getElementById('changePasswordModal');
        if (!modal) return;
        modal.classList.remove('open');
        const form = document.getElementById('changePasswordForm');
        if (form) form.reset();
    }

    function openAdminModal() {
        const modal = document.getElementById('adminTeachersModal');
        if (!modal) return;
        modal.classList.add('open');
    }

    function closeAdminModal() {
        const modal = document.getElementById('adminTeachersModal');
        if (!modal) return;
        modal.classList.remove('open');
        if (window.location.hash === '#admin-teachers') {
            window.history.replaceState({}, '', window.location.pathname + window.location.search);
        }
    }

    function openCreateQuestionModal() {
        const modal = document.getElementById('createQuestionModal');
        if (!modal) return;
        modal.classList.add('open');
        if (typeof initCkEditors === 'function') {
            initCkEditors();
        }
        const firstInput = document.getElementById('new_qno_input');
        if (firstInput) setTimeout(() => firstInput.focus(), 50);
    }

    function closeCreateQuestionModal() {
        const modal = document.getElementById('createQuestionModal');
        if (!modal) return;
        modal.classList.remove('open');
    }

    function openFilterModal() {
        const modal = document.getElementById('filterModal');
        if (!modal) return;
        modal.classList.add('open');
        const searchEl = document.getElementById('search-input');
        if (searchEl) setTimeout(() => searchEl.focus(), 50);
    }

    function closeFilterModal() {
        const modal = document.getElementById('filterModal');
        if (!modal) return;
        modal.classList.remove('open');
    }

    function toggleAppMenu(event) {
        if (event) event.stopPropagation();
        const dd = document.getElementById('appMenuDropdown');
        const btn = document.getElementById('appMenuBtn');
        if (!dd || !btn) return;
        const willOpen = !dd.classList.contains('open');
        dd.classList.toggle('open', willOpen);
        btn.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
    }

    function closeAppMenu() {
        const dd = document.getElementById('appMenuDropdown');
        const btn = document.getElementById('appMenuBtn');
        if (dd) dd.classList.remove('open');
        if (btn) btn.setAttribute('aria-expanded', 'false');
    }

    function openImportBankModal() {
        const modal = document.getElementById('importCreateBankModal');
        if (!modal) return;
        modal.classList.add('open');
    }

    function closeImportBankModal() {
        const modal = document.getElementById('importCreateBankModal');
        if (!modal) return;
        modal.classList.remove('open');
    }

    function openSelectUserModal() {
        const modal = document.getElementById('selectUserModal');
        if (!modal) return;
        modal.classList.add('open');
        const sel = document.getElementById('select-user-dropdown');
        if (sel) setTimeout(() => sel.focus(), 50);
    }

    function closeSelectUserModal() {
        const modal = document.getElementById('selectUserModal');
        if (!modal) return;
        modal.classList.remove('open');
    }

    function dismissFlashToast() {
        const toast = document.getElementById('flashToast');
        if (!toast || toast.dataset.dismissing === '1') return;
        toast.dataset.dismissing = '1';
        toast.classList.add('hiding');
        setTimeout(() => { if (toast.parentNode) toast.parentNode.removeChild(toast); }, 360);
    }

    document.addEventListener('click', function(e) {
        const wrap = document.getElementById('appMenuWrap');
        if (wrap && !wrap.contains(e.target)) {
            closeAppMenu();
        }
    });

    window.addEventListener('DOMContentLoaded', function() {
        const toast = document.getElementById('flashToast');
        if (toast) {
            const delay = toast.classList.contains('error') ? 6000 : 3500;
            let timer = setTimeout(dismissFlashToast, delay);
            toast.addEventListener('mouseenter', function() { clearTimeout(timer); });
            toast.addEventListener('mouseleave', function() { timer = setTimeout(dismissFlashToast, 1800); });
        }
        if (window.location.hash === '#select-bank') {
            openSelectBankModal();
        } else if (window.location.hash === '#load-paper') {
            openLoadPaperModal();
        } else if (window.location.hash === '#change-password') {
            openChangePassword();
        } else if (window.location.hash === '#admin-teachers') {
            openAdminModal();
        } else if (window.location.hash === '#create-question') {
            openCreateQuestionModal();
        } else if (window.location.hash === '#filter-questions') {
            openFilterModal();
        } else if (window.location.hash === '#import-create-bank') {
            openImportBankModal();
        } else if (window.location.hash === '#select-user') {
            openSelectUserModal();
        }
    });
</script>
</head>
<body>

<div class="app-header-bar">
    <div class="app-brand">
        <span class="app-logo" aria-hidden="true">
            <svg width="38" height="38" viewBox="0 0 40 40" fill="none" xmlns="http://www.w3.org/2000/svg">
                <rect x="6" y="4" width="28" height="32" rx="4" stroke="rgba(255,255,255,0.38)" stroke-width="1.5"/>
                <path d="M25 4V11H32" stroke="rgba(255,255,255,0.38)" stroke-width="1.5" stroke-linejoin="round"/>
                <text x="20" y="25" text-anchor="middle" font-family="system-ui, -apple-system, Arial, sans-serif" font-size="13" font-weight="800" fill="#ffffff" letter-spacing="0.5">QPG</text>
            </svg>
        </span>
        <h1 style="margin-bottom: 0;">Question Paper Generator</h1>
    </div>
    <div class="app-header-controls">
        <span class="app-user-badge">
            <?php echo h($activeOwnerId !== (int) $loggedInUser['id'] ? $loggedInUser['display_name'] . ' / ' . $activeOwner['display_name'] : $loggedInUser['display_name']) ?>
        </span>
        <div id="appMenuWrap" class="app-menu-wrap">
        <button type="button" id="appMenuBtn" class="app-menu-btn" onclick="toggleAppMenu(event)" aria-haspopup="true" aria-expanded="false" aria-label="Menu" title="Menu">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true">
                <line x1="4" y1="6" x2="20" y2="6"></line>
                <line x1="4" y1="12" x2="20" y2="12"></line>
                <line x1="4" y1="18" x2="20" y2="18"></line>
            </svg>
        </button>
        <div id="appMenuDropdown" class="app-menu-dropdown" role="menu">
            <a href="#select-bank" class="app-menu-item" role="menuitem" onclick="closeAppMenu(); openSelectBankModal(); return false;">📚 Select Question Bank</a>
            <a href="#load-paper" class="app-menu-item" role="menuitem" onclick="closeAppMenu(); openLoadPaperModal(); return false;">📂 Load/Manage Papers</a>
            <a href="#import-create-bank" class="app-menu-item" role="menuitem" onclick="closeAppMenu(); openImportBankModal(); return false;">➕ <?php echo isAdmin() ? 'Add/Create Question Bank' : 'Create Question Bank' ?></a>
            <div class="app-menu-divider"></div>
            <?php if (isAdmin()): ?>
                <a href="#select-user" class="app-menu-item" role="menuitem" onclick="closeAppMenu(); openSelectUserModal(); return false;">👤 Select User</a>
                <a href="#admin-teachers" class="app-menu-item" role="menuitem" onclick="closeAppMenu(); openAdminModal(); return false;">🛠️ Manage Users</a>
            <?php endif; ?>
            <a href="#change-password" class="app-menu-item" role="menuitem" onclick="closeAppMenu(); openChangePassword(); return false;">🔑 Change Password</a>
            <div class="app-menu-divider"></div>
            <a href="?logout=1" class="app-menu-item danger-item" role="menuitem">🚪 Logout</a>
        </div>
        </div>
    </div>
</div>

<?php if ($message !== '' && $flashTarget !== 'admin_teachers'): ?>
<div id="flashToast" class="notice <?php echo h($messageType) ?> flash-toast" role="status" aria-live="polite">
    <span><?php echo h($message) ?></span>
    <button type="button" class="flash-toast-close" onclick="dismissFlashToast();" aria-label="Dismiss">&times;</button>
</div>
<?php endif; ?>

<?php if (isAdmin()): ?>
<div id="selectUserModal" class="teacher-modal-overlay" role="dialog" aria-modal="true" aria-labelledby="selectUserTitle" onclick="closeSelectUserModal();">
    <div class="teacher-modal" onclick="event.stopPropagation();">
        <div class="teacher-modal-header">
            <h3 id="selectUserTitle">Select User</h3>
            <button type="button" class="teacher-modal-close" onclick="closeSelectUserModal();" aria-label="Close">&times;</button>
        </div>
        <p class="small" style="margin-top:0;">Currently active: <b><?php echo h($activeOwner['display_name']) ?></b> — <?php echo h($activeOwner['subject']) ?></p>
        <form method="get" style="margin:0;">
            <select name="owner" id="select-user-dropdown" onchange="if(typeof showLoadingOverlay === 'function') showLoadingOverlay('Switching User Workspace...'); this.form.submit();" style="width:100%;">
                <option value="<?php echo (int) $loggedInUser['id'] ?>" <?php echo $activeOwnerId === (int) $loggedInUser['id'] ? 'selected' : '' ?>>Administrator / Own</option>
                <?php foreach (teacherUsers() as $teacher): ?>
                    <option value="<?php echo (int) $teacher['id'] ?>" <?php echo $activeOwnerId === (int) $teacher['id'] ? 'selected' : '' ?>><?php echo h($teacher['display_name'] . ' — ' . $teacher['subject']) ?></option>
                <?php endforeach; ?>
            </select>
        </form>
        <div class="teacher-modal-actions">
            <button type="button" class="secondary" onclick="closeSelectUserModal();">Close</button>
        </div>
    </div>
</div>
<?php endif; ?>

<div id="changePasswordModal" class="teacher-modal-overlay" role="dialog" aria-modal="true" aria-labelledby="changePasswordTitle" onclick="closeChangePassword();">
    <div class="teacher-modal" onclick="event.stopPropagation();">
        <div class="teacher-modal-header">
            <h3 id="changePasswordTitle">Change Password</h3>
            <button type="button" class="teacher-modal-close" onclick="closeChangePassword();" aria-label="Close">&times;</button>
        </div>
        <form method="post" id="changePasswordForm">
            <input type="hidden" name="csrf" value="<?php echo h($csrf) ?>">
            <input type="hidden" name="change_password" value="1">
            <div style="display:grid; grid-template-columns:1fr; gap:10px;">
                <div>
                    <label for="cp_current_password" style="display:block; font-weight:bold; margin-bottom:4px;">Current password</label>
                    <input type="password" name="current_password" id="cp_current_password" required autocomplete="current-password" style="width:100%; box-sizing:border-box;">
                </div>
                <div>
                    <label for="cp_new_password" style="display:block; font-weight:bold; margin-bottom:4px;">New password</label>
                    <input type="password" name="new_password" id="cp_new_password" minlength="6" required autocomplete="new-password" style="width:100%; box-sizing:border-box;">
                </div>
                <div>
                    <label for="cp_confirm_password" style="display:block; font-weight:bold; margin-bottom:4px;">Confirm new password</label>
                    <input type="password" name="confirm_password" id="cp_confirm_password" minlength="6" required autocomplete="new-password" style="width:100%; box-sizing:border-box;">
                </div>
                <div class="small">Use at least 6 characters. Your password is stored securely as a hash and cannot be viewed by the administrator.</div>
            </div>
            <div class="teacher-modal-actions">
                <button type="button" class="secondary" onclick="closeChangePassword();">Cancel</button>
                <button class="primary" type="submit">Change Password</button>
            </div>
        </form>
    </div>
</div>

<?php if (isAdmin()): ?>
<div id="adminTeachersModal" class="teacher-modal-overlay" role="dialog" aria-modal="true" aria-labelledby="adminTeachersTitle" onclick="closeAdminModal();">
    <div class="teacher-modal teacher-modal-wide" onclick="event.stopPropagation();">
        <div class="teacher-modal-header">
            <h3 id="adminTeachersTitle">Manage Users</h3>
            <button type="button" class="teacher-modal-close" onclick="closeAdminModal();" aria-label="Close">&times;</button>
        </div>
        <?php if ($message !== '' && $flashTarget === 'admin_teachers'): ?>
            <div class="notice <?php echo h($messageType) ?>" style="margin-bottom:12px;"><?php echo h($message) ?></div>
        <?php endif; ?>
        <?php $basketEditSettingEnabled = ! empty(loadAppSettings()['allow_basket_question_edit']); ?>
        <div style="display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:10px; background:#f8fafc; border:1px solid #cbd5e1; border-radius:8px; padding:10px 14px; margin-bottom:15px;">
            <div>
                <div style="font-weight:bold; color:#1e293b;">Basket Question Editing (Non-Admin Users)</div>
                <div class="small" style="margin-top:2px;">
                    Status:
                    <?php if ($basketEditSettingEnabled): ?>
                        <span style="color:#2e7d32; font-weight:bold;">Enabled</span> — Teachers can edit questions inside Section 2 (Basket).
                    <?php else: ?>
                        <span style="color:#c62828; font-weight:bold;">Disabled</span> — Only Administrator can edit questions in Section 2 (Section Heading &amp; Order remain editable).
                    <?php endif; ?>
                </div>
            </div>
            <form method="post" style="margin:0;">
                <input type="hidden" name="csrf" value="<?php echo h($csrf) ?>">
                <input type="hidden" name="admin_user_action" value="toggle_basket_question_edit">
                <button type="submit" class="<?php echo $basketEditSettingEnabled ? 'edit' : 'success' ?>">
                    <?php echo $basketEditSettingEnabled ? 'Disable for Teachers' : 'Enable for Teachers' ?>
                </button>
            </form>
        </div>
        <form method="post" class="grid" style="margin-bottom:15px;">
            <input type="hidden" name="csrf" value="<?php echo h($csrf) ?>">
            <input type="hidden" name="admin_user_action" value="create_teacher">
            <input type="text" name="new_username" placeholder="Username" required>
            <input type="text" name="new_display_name" placeholder="Teacher name" required>
            <input type="text" name="new_subject" placeholder="Subject" required>
            <input type="password" name="new_password" placeholder="Initial password" minlength="6" required>
            <button class="primary">+ Create Teacher</button>
        </form>
        <p class="small" style="margin-bottom:10px;">Use <b>Edit</b> to change the teacher's name, username, subject or optionally set a new password. The teacher's existing question-bank and saved-paper folder is preserved when the username is changed.</p>
        <div class="table-responsive">
            <table>
                <tr><th>Teacher</th><th>Username</th><th>Subject</th><th>Status</th><th>Actions</th></tr>
                <?php foreach (teacherUsers() as $teacher): ?>
                <tr>
                    <td><?php echo h($teacher['display_name']) ?></td>
                    <td><?php echo h($teacher['username']) ?></td>
                    <td><?php echo h($teacher['subject']) ?></td>
                    <td><?php echo $teacher['active'] ? '<span style="color:#2e7d32;font-weight:bold;">Active</span>' : '<span style="color:#c62828;font-weight:bold;">Disabled</span>' ?></td>
                    <td style="white-space:nowrap;">
                        <button type="button" class="primary teacher-edit-btn"
                            data-id="<?php echo (int) $teacher['id'] ?>"
                            data-name="<?php echo h($teacher['display_name']) ?>"
                            data-username="<?php echo h($teacher['username']) ?>"
                            data-subject="<?php echo h($teacher['subject']) ?>">Edit</button>
                        <form method="post" style="display:inline-block; margin-left:5px;">
                            <input type="hidden" name="csrf" value="<?php echo h($csrf) ?>">
                            <input type="hidden" name="admin_user_action" value="toggle_teacher">
                            <input type="hidden" name="teacher_id" value="<?php echo (int) $teacher['id'] ?>">
                            <button type="submit" class="<?php echo $teacher['active'] ? 'edit' : 'success' ?>"><?php echo $teacher['active'] ? 'Disable' : 'Enable' ?></button>
                        </form>
                        <form method="post" style="display:inline-block; margin-left:5px;" onsubmit="if (!confirm('Are you sure you want to delete user ' + <?php echo h(json_encode(($teacher['display_name'] ?? '') . ' (' . ($teacher['username'] ?? '') . ')')) ?> + '?\n\nThis removes the user account while preserving their question banks and saved papers.')) { return false; } const btn = this.querySelector('button[type=submit]'); if (btn) btn.disabled = true; return true;">
                            <input type="hidden" name="csrf" value="<?php echo h($csrf) ?>">
                            <input type="hidden" name="admin_user_action" value="delete_teacher">
                            <input type="hidden" name="teacher_id" value="<?php echo (int) $teacher['id'] ?>">
                            <button type="submit" class="danger">🗑 Delete</button>
                        </form>
                    </td>
                </tr>
                <?php endforeach; ?>
            </table>
        </div>
        <div class="teacher-modal-actions">
            <button type="button" class="secondary" onclick="closeAdminModal();">Close</button>
        </div>
    </div>
</div>
<?php endif; ?>

<?php if (isAdmin()): ?>
<div id="teacherEditModal" class="teacher-modal-overlay teacher-modal-top" role="dialog" aria-modal="true" aria-labelledby="teacherEditTitle">
    <div class="teacher-modal" onclick="event.stopPropagation();">
        <div class="teacher-modal-header">
            <h3 id="teacherEditTitle">Edit Teacher</h3>
            <button type="button" class="teacher-modal-close" id="teacherEditClose" aria-label="Close">&times;</button>
        </div>
        <form method="post" id="teacherEditForm">
            <input type="hidden" name="csrf" value="<?php echo h($csrf) ?>">
            <input type="hidden" name="admin_user_action" value="edit_teacher">
            <input type="hidden" name="teacher_id" id="edit_teacher_id" value="">
            <div class="teacher-modal-grid">
                <div>
                    <label for="edit_display_name">Teacher Name</label>
                    <input type="text" name="edit_display_name" id="edit_display_name" required>
                </div>
                <div>
                    <label for="edit_username">Username</label>
                    <input type="text" name="edit_username" id="edit_username" minlength="3" required>
                </div>
                <div class="full">
                    <label for="edit_subject">Subject</label>
                    <input type="text" name="edit_subject" id="edit_subject" required>
                </div>
                <div class="full">
                    <label for="edit_password">New Password <span class="small">(leave blank to keep current password)</span></label>
                    <input type="password" name="edit_password" id="edit_password" minlength="6" autocomplete="new-password" placeholder="Optional new password">
                </div>
            </div>
            <div class="teacher-modal-actions">
                <button type="button" id="teacherEditCancel">Cancel</button>
                <button type="submit" class="primary">Save Changes</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<div id="selectBankModal" class="teacher-modal-overlay" role="dialog" aria-modal="true" aria-labelledby="selectBankTitle" onclick="closeSelectBankModal();">
    <div class="teacher-modal" onclick="event.stopPropagation();">
        <div class="teacher-modal-header">
            <h3 id="selectBankTitle">Select Question Bank</h3>
            <button type="button" class="teacher-modal-close" onclick="closeSelectBankModal();" aria-label="Close">&times;</button>
        </div>
        <form method="get" id="select-bank-form">
            <select name="bank" id="bank-select" data-current="<?php echo h($selectedBank) ?>" onchange="handleBankChange(this)" style="width: 100%; margin-bottom: 10px;">
                <option value="">-- None --</option>
            <?php foreach ($questionBanks as $bank): ?>
                <option value="<?php echo h($bank) ?>" <?php echo $bank === $selectedBank ? 'selected' : '' ?>><?php echo h($bank) ?></option>
            <?php endforeach; ?>
            </select>
        </form>
        <div class="stat">
            Selected: <b><?php echo $isCreatingNewBank ? '<span style="color:#0e7490;">New Question Bank (Unsaved XLSX)</span>' : h($selectedBank ?: 'None') ?></b><br>
            Total questions: <b><?php echo count($questions) ?></b>
        </div>
        <?php if (isAdmin() && $selectedBank !== '' && ! $isCreatingNewBank): ?>
            <form method="post" id="delete-bank-form" style="margin-top:10px;">
                <input type="hidden" name="csrf" value="<?php echo h($csrf) ?>">
                <input type="hidden" name="delete_bank" value="1">
                <input type="hidden" name="delete_bank_name" value="<?php echo h($selectedBank) ?>">
                <button type="submit" class="danger" style="width:100%;" onclick="return confirmDeleteQuestionBank();">🗑 Delete Question Bank</button>
            </form>
        <?php endif; ?>
        <div class="teacher-modal-actions">
            <button type="button" class="secondary" onclick="closeSelectBankModal();">Close</button>
        </div>
    </div>
</div>

<div id="loadPaperModal" class="teacher-modal-overlay" role="dialog" aria-modal="true" aria-labelledby="loadPaperTitle" onclick="closeLoadPaperModal();">
    <div class="teacher-modal" onclick="event.stopPropagation();">
        <div class="teacher-modal-header">
            <h3 id="loadPaperTitle">Load/Manage Papers</h3>
            <button type="button" class="teacher-modal-close" onclick="closeLoadPaperModal();" aria-label="Close">&times;</button>
        </div>
        <p class="small" style="margin-top:0;">Restore or delete previously generated QP files.</p>
        <form method="post" id="load-paper-form">
            <input type="hidden" name="csrf" value="<?php echo h($csrf) ?>">
            <select name="saved_paper_path" id="saved-paper-select" data-current="<?php echo h((string) ($_SESSION['loaded_paper_path'] ?? '')) ?>" onchange="handleSavedPaperChange(this)" style="width: 100%; margin-bottom: 12px;">
                <option value="">-- Select a saved paper --</option>
                <?php foreach ($savedPapersList as $sp): ?>
                    <option value="<?php echo h($sp['path']) ?>" <?php echo((string) ($_SESSION['loaded_paper_path'] ?? '') === (string) $sp['path']) ? 'selected' : '' ?>><?php echo h($sp['label']) ?></option>
                <?php endforeach; ?>
            </select>
            <div style="display: flex; gap: 8px; justify-content: flex-end;">
                <button type="submit" class="danger" name="delete_paper" value="1" onclick="if(!this.form.saved_paper_path.value){ alert('Please select a paper first.'); return false; } return confirm('Are you sure you want to permanently delete this saved paper?');">🗑 Delete</button>
                <button type="button" class="secondary" onclick="closeLoadPaperModal();">Close</button>
            </div>
        </form>
    </div>
</div>

<?php if (! empty($basket)): ?>
    <?php
        $blueprint          = [];
        $uniqueTypes        = [];
        $grandTotalMarks    = 0;
        $grandTotalQs       = 0;
        $categoryTotalMarks = [];
        $sectionQuestionIds = [];

        foreach ($basket as $id => $q) {
            $chap = trim($q['Chapter']);
            if ($chap === '') {
                $chap = 'Uncategorized';
            }

            $secKey = getSectionKey($q);
            $mks    = (int) $q['Marks'];

            if (! in_array($secKey, $uniqueTypes)) {
                $uniqueTypes[]               = $secKey;
                $categoryTotalMarks[$secKey] = 0;
                $sectionQuestionIds[$secKey] = [];
            }

            if (! isset($blueprint[$chap])) {
                $blueprint[$chap] = ['total_marks' => 0, 'total_qs' => 0, 'types' => [], 'ids_by_type' => []];
            }
            if (! isset($blueprint[$chap]['types'][$secKey])) {
                $blueprint[$chap]['types'][$secKey]       = 0;
                $blueprint[$chap]['ids_by_type'][$secKey] = [];
            }

            $blueprint[$chap]['types'][$secKey]++;
            $blueprint[$chap]['ids_by_type'][$secKey][] = (string) $id;
            $blueprint[$chap]['total_marks']           += $mks;
            $blueprint[$chap]['total_qs']++;

            $sectionQuestionIds[$secKey][] = (string) $id;
            $categoryTotalMarks[$secKey]  += $mks;
            $grandTotalMarks              += $mks;
            $grandTotalQs++;
        }

        usort($uniqueTypes, function ($a, $b) {
            $wA = getSectionOrder($a);
            $wB = getSectionOrder($b);
            if ($wA === $wB) {
                return strnatcmp($a, $b);
            }

            return $wA <=> $wB;
        });

        $blueprintSectionRomans = [];
        $allSectionHashes       = [];
        $allBasketRowIds        = [];
        foreach ($uniqueTypes as $sectionIndex => $sectionType) {
            $blueprintSectionRomans[$sectionType] = sectionOrderRoman($sectionIndex);
            $allSectionHashes[]                   = md5($sectionType);
            foreach ($sectionQuestionIds[$sectionType] ?? [] as $sid) {
                $allBasketRowIds[] = $sid;
            }
        }

        ksort($blueprint);
    ?>
    <div id="basket-blueprint-container" class="blueprint-card">
        <div class="blueprint-header">
            <h3 class="blueprint-title">
                <a href="#basket-section" class="blueprint-title-link" onclick="const el = document.getElementById('basket-section'); if (el) { el.scrollIntoView({ behavior: 'smooth', block: 'start' }); return false; }" title="Go to 2. Selected Questions in Basket">
                    📊 Basket Summary (Blueprint)
                    <span class="blueprint-jump-hint">↓ Section 2</span>
                </a>
            </h3>
            <div class="blueprint-kpis">
                <span class="blueprint-kpi">Chapters: <strong><?php echo count($blueprint) ?></strong></span>
                <span class="blueprint-kpi">Sections: <strong><?php echo count($uniqueTypes) ?></strong></span>
                <span class="blueprint-kpi">Questions: <strong><?php echo $grandTotalQs ?></strong></span>
                <span class="blueprint-kpi kpi-accent">Weightage: <strong><?php echo $grandTotalMarks ?> Marks</strong></span>
            </div>
        </div>
        <div class="blueprint-table-wrap">
            <table class="blueprint-table">
                <thead>
                <tr>
                    <th style="text-align:left;">Chapter</th>
                    <?php foreach ($uniqueTypes as $type):
                            $tHash = md5($type);
                    ?>
                        <th id="blueprint_th_<?php echo $tHash ?>" style="text-align:center;" title="<?php echo h(getSectionHeading($type)) ?>"><?php echo h($blueprintSectionRomans[$type] ?? '') ?></th>
                    <?php endforeach; ?>
                    <th class="bp-total-col" style="text-align:center;">Total Qs</th>
                    <th class="bp-total-col" style="text-align:center;">Weightage</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($blueprint as $chap => $data):
                    $pct               = $grandTotalMarks > 0 ? round(($data['total_marks'] / $grandTotalMarks) * 100) : 0;
                    $chapIds           = [];
                    $chapSectionHashes = [];
                    foreach ($uniqueTypes as $orderedType) {
                        if (! empty($data['ids_by_type'][$orderedType])) {
                            $chapSectionHashes[] = md5($orderedType);
                            foreach ($data['ids_by_type'][$orderedType] as $cid) {
                                $chapIds[] = $cid;
                            }
                        }
                    }
                ?>
                <tr>
                    <td><b><?php echo h($chap) ?></b></td>
                    <?php foreach ($uniqueTypes as $type): ?>
                        <td style="text-align:center;">
                            <?php if (isset($data['types'][$type])):
                                $cellIds = $data['ids_by_type'][$type] ?? [];
                            ?>
                                <button type="button"
                                        class="bp-count-pill bp-count-link"
                                        data-ids="<?php echo h(json_encode($cellIds)) ?>"
                                        data-hashes="<?php echo h(json_encode([md5($type)])) ?>"
                                        onclick="jumpToBasketFromBlueprint(this);"
                                        title="Go to <?php echo (int) $data['types'][$type] === 1 ? 'this question' : 'these ' . (int) $data['types'][$type] . ' questions (click again to cycle)' ?> in Section 2"><?php echo (int) $data['types'][$type] ?></button>
                            <?php else: ?>
                                <span class="bp-zero">—</span>
                            <?php endif; ?>
                        </td>
                    <?php endforeach; ?>
                    <td style="text-align:center; background:#f7fcf6;">
                        <button type="button"
                                class="bp-inline-link"
                                data-ids="<?php echo h(json_encode($chapIds)) ?>"
                                data-hashes="<?php echo h(json_encode($chapSectionHashes)) ?>"
                                onclick="jumpToBasketFromBlueprint(this);"
                                title="Go to <?php echo h($chap) ?> questions in Section 2"><?php echo (int) $data['total_qs'] ?></button>
                    </td>
                    <td class="bp-weight-cell" style="text-align:center; background:#f7fcf6;">
                        <div><b><?php echo $data['total_marks'] ?></b> <span style="font-size:12px; color:#4b6b4d;">(<?php echo $pct ?>%)</span></div>
                        <div class="bp-weight-bar"><div class="bp-weight-fill" style="width:<?php echo min(100, max(0, $pct)) ?>%;"></div></div>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
                <tfoot>
                <tr>
                    <td>GRAND TOTAL</td>
                    <?php foreach ($uniqueTypes as $type):
                            $colIds      = $sectionQuestionIds[$type] ?? [];
                            $colTotalQs  = count($colIds);
                            $colTotalMks = $categoryTotalMarks[$type] ?? 0;
                    ?>
                        <td style="text-align:center;">
                            <button type="button"
                                    class="bp-inline-link"
                                    data-ids="<?php echo h(json_encode($colIds)) ?>"
                                    data-hashes="<?php echo h(json_encode([md5($type)])) ?>"
                                    onclick="jumpToBasketFromBlueprint(this);"
                                    title="Go to Section <?php echo h($blueprintSectionRomans[$type] ?? '') ?> questions in Section 2"><?php echo $colTotalQs ?></button>
                            <span style="font-weight:normal; color:#3b5c3e;">(<?php echo $colTotalMks ?>M)</span>
                        </td>
                    <?php endforeach; ?>
                    <td class="bp-grand-accent" style="text-align:center;">
                        <button type="button"
                                class="bp-inline-link"
                                data-ids="<?php echo h(json_encode($allBasketRowIds)) ?>"
                                data-hashes="<?php echo h(json_encode($allSectionHashes)) ?>"
                                onclick="jumpToBasketFromBlueprint(this);"
                                title="Expand and jump to Basket questions"><?php echo $grandTotalQs ?></button>
                    </td>
                    <td class="bp-grand-accent" style="text-align:center;"><?php echo $grandTotalMarks ?></td>
                </tr>
                </tfoot>
            </table>
        </div>
    </div>
<?php endif; ?>

<?php if (! $questions && $selectedBank === '' && ! $isCreatingNewBank && empty($basket)): ?>
<div class="welcome-hub" role="region" aria-label="Workspace Getting Started">
    <div class="welcome-hub-top">
        <div>
            <h2 class="welcome-hub-title">Welcome, <?php echo h($loggedInUser['display_name']) ?></h2>
            <p class="welcome-hub-subtitle">
                <?php if ($activeOwnerId !== (int) $loggedInUser['id']): ?>
                    Active Workspace: <b><?php echo h($activeOwner['display_name']) ?></b> (<?php echo h($activeOwner['subject']) ?>).
                <?php elseif (trim((string) ($activeOwner['subject'] ?? '')) !== ''): ?>
                    Subject: <b><?php echo h($activeOwner['subject']) ?></b>.
                <?php endif; ?>
                Select an action below or open the <b>Menu (☰)</b> at the top right to continue.
            </p>
            <div class="welcome-stats">
                <span class="welcome-stat-pill">📚 Question Banks: <b><?php echo count($questionBanks) ?></b></span>
                <span class="welcome-stat-pill">📂 Saved Papers: <b><?php echo count($savedPapersList) ?></b></span>
            </div>
        </div>
        <button type="button" class="welcome-menu-cta" onclick="window.scrollTo({ top: 0, behavior: 'smooth' }); toggleAppMenu(event);">
            ☰ Open Menu
        </button>
    </div>

    <div class="welcome-grid">
        <a href="#select-bank" class="welcome-action-card primary-card" onclick="openSelectBankModal(); return false;">
            <span class="welcome-action-icon" aria-hidden="true">📚</span>
            <span class="welcome-action-heading">
                <span>Select Question Bank</span>
                <span class="welcome-action-arrow" aria-hidden="true">→</span>
            </span>
            <span class="welcome-action-desc">
                <?php echo count($questionBanks) > 0 ? 'Choose from ' . count($questionBanks) . ' available Excel question bank(s) to browse and select questions.' : 'No question banks found yet — create or add one to get started.' ?>
            </span>
        </a>

        <a href="#load-paper" class="welcome-action-card" onclick="openLoadPaperModal(); return false;">
            <span class="welcome-action-icon" aria-hidden="true">📂</span>
            <span class="welcome-action-heading">
                <span>Load / Manage Papers</span>
                <span class="welcome-action-arrow" aria-hidden="true">→</span>
            </span>
            <span class="welcome-action-desc">
                <?php echo count($savedPapersList) > 0 ? 'Reopen, edit, or print from ' . count($savedPapersList) . ' saved question paper(s).' : 'No saved papers yet — build a paper and save it here.' ?>
            </span>
        </a>

        <a href="#import-create-bank" class="welcome-action-card" onclick="openImportBankModal(); return false;">
            <span class="welcome-action-icon" aria-hidden="true">➕</span>
            <span class="welcome-action-heading">
                <span><?php echo isAdmin() ? 'Add / Create Question Bank' : 'Create Question Bank' ?></span>
                <span class="welcome-action-arrow" aria-hidden="true">→</span>
            </span>
            <span class="welcome-action-desc">
                <?php echo isAdmin() ? 'Import an existing .xlsx bank or create a new one using the built-in template.' : 'Start a new Excel question bank using the built-in template.' ?>
            </span>
        </a>
    </div>

    <div class="welcome-quick-links">
        <span class="small" style="font-weight:bold; color:#475569; margin-right:4px;">More from Menu:</span>
        <?php if (isAdmin()): ?>
            <a href="#select-user" class="welcome-quick-link" onclick="openSelectUserModal(); return false;">👤 Select User</a>
            <a href="#admin-teachers" class="welcome-quick-link" onclick="openAdminModal(); return false;">🛠️ Manage Users</a>
        <?php endif; ?>
        <a href="#change-password" class="welcome-quick-link" onclick="openChangePassword(); return false;">🔑 Change Password</a>
    </div>
</div>
<?php endif; ?>

<?php if ($questions || $selectedBank !== '' || $isCreatingNewBank): ?>
<?php
    $activeFilterParts = [];
    if ($searchQuery !== '') {
        $activeFilterParts[] = 'Search: "' . $searchQuery . '"';
    }
    if ($selectedCategory !== 'All') {
        $activeFilterParts[] = 'Category: ' . $selectedCategory;
    }
    if ($selectedMarks !== 'All') {
        $activeFilterParts[] = 'Marks: ' . $selectedMarks;
    }
    if ($selectedChapter !== 'All') {
        $activeFilterParts[] = 'Chapter: ' . $selectedChapter;
    }
    if ($selectedDifficulty !== 'All') {
        $activeFilterParts[] = 'Difficulty: ' . $selectedDifficulty;
    }
?>
<div id="available-questions-section" tabindex="-1" style="margin-bottom: 10px; outline: none;">
    <h2 style="margin: 0;">1. Available Questions</h2>
    <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px; flex-wrap: wrap; margin-top: 4px;">
        <div class="available-qb-label" title="<?php echo h($isCreatingNewBank ? 'New Question Bank (Unsaved XLSX)' : ($selectedBank ?: 'None')) ?>">
            <?php if ($isCreatingNewBank): ?>
                <span class="available-qb-name" style="color:#0e7490;">New Question Bank (Unsaved XLSX)</span>
            <?php else: ?>
                <span class="available-qb-name"><?php echo h($selectedBank ?: 'None') ?></span>
            <?php endif; ?>
            <span class="available-qb-count">(<?php echo count($questions) ?>)</span>
        </div>
        <?php if ($questions): ?>
            <div style="display: flex; gap: 8px; align-items: center; flex-wrap: wrap; margin-left: auto;">
                <a href="#filter-questions" onclick="openFilterModal(); return false;" style="background: #7b1fa2; color: #fff; text-decoration: none; padding: 7px 14px; border-radius: 4px; font-weight: bold; font-size: 14px; white-space: nowrap;">🔍 Filter &amp; Search<?php echo ! empty($activeFilterParts) ? ' (' . count($activeFilterParts) . ')' : '' ?></a>
                <?php if (! empty($activeFilterParts)): ?>
                    <a href="?bank=<?php echo urlencode($selectedBank) ?>&keep_basket=1" style="background: #2e7d32; color: #fff; text-decoration: none; padding: 7px 12px; border-radius: 4px; font-weight: bold; font-size: 13px; white-space: nowrap;">Reset Filters</a>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <a href="#create-question" onclick="openCreateQuestionModal(); return false;" style="background: #d97706; color: #fff; text-decoration: none; padding: 7px 14px; border-radius: 4px; font-weight: bold; font-size: 14px; white-space: nowrap; margin-left: auto;">+ Create New Question</a>
        <?php endif; ?>
    </div>
</div>

<div id="createQuestionModal" class="teacher-modal-overlay<?php echo($isCreatingNewBank || $keepCreateQuestionOpen) ? ' open' : '' ?>" role="dialog" aria-modal="true" aria-labelledby="createQuestionTitle" onclick="closeCreateQuestionModal();">
    <div class="teacher-modal teacher-modal-wide" onclick="event.stopPropagation();">
        <div class="teacher-modal-header">
            <h3 id="createQuestionTitle">Create New Question <?php if ($isCreatingNewBank): ?><span class="badge" style="background:#0e7490; color:#fff; margin-left:8px; font-size:12px;">New Question Bank Mode — Template Headers Ready</span><?php endif; ?></h3>
            <button type="button" class="teacher-modal-close" onclick="closeCreateQuestionModal();" aria-label="Close">&times;</button>
        </div>
        <?php if ($isCreatingNewBank): ?>
            <div style="background:#e0f2fe; border:1px solid #7dd3fc; color:#0c4a6e; padding:8px 12px; border-radius:4px; margin-bottom:12px; font-size:14px;">
                <b>Template Header Format Loaded:</b> <code>Qno, Chapter, Category, Marks, Difficulty, Question_Text, Option_A, Option_B, Option_C, Option_D, Correct_Option, Answer_Text</code>.<br>
                Enter your first question below and click <b>Save Question to Excel File</b> — you will be asked to name and save the <code>.xlsx</code> file.
            </div>
        <?php endif; ?>
        <form method="post" id="add-question-form" style="margin:0;">
            <input type="hidden" name="csrf" value="<?php echo h($csrf) ?>">
            <input type="hidden" name="new_bank_filename" id="hiddenNewBankFilename" value="">
            <div class="grid" style="margin-bottom: 10px;">
                <div><label class="large" style="font-weight: bold;">Q.No (Optional)</label><input type="text" name="new_qno" id="new_qno_input" placeholder="Auto if blank" style="width:100%;"></div>
                <div><label class="large" style="font-weight: bold;">Difficulty (Optional)</label><input placeholder="Easy/Average/Difficult" type="text" name="new_difficulty" style="width:100%; text-transform:uppercase;" oninput="this.value = this.value.toUpperCase();"></div>
                <div><label class="large" style="font-weight: bold; color: red">Chapter *</label><input type="text" name="new_chapter" id="new_chapter_input" required style="width:100%; text-transform:uppercase;" oninput="this.value = this.value.toUpperCase();"></div>
                <div><label class="large" style="font-weight: bold; color: red">Category *</label><input type="text" name="new_category" placeholder="e.g. MCQ, SHORT" required style="width:100%; text-transform:uppercase;" oninput="this.value = this.value.toUpperCase();"></div>
                <div><label class="large" style="font-weight: bold; color: red">Marks *</label><input type="number" name="new_marks" required min="0.01" step="any" inputmode="decimal" style="width:100%;" oninput="if (this.value !== '' && parseFloat(this.value) <= 0) this.setCustomValidity('Marks must be a positive value.'); else this.setCustomValidity('');"></div>
            </div>

            <label class="large" style="font-weight: bold; color: red; display:block; margin-bottom:4px;">Question Text *</label>
            <textarea name="new_question" id="new_question_editor" class="ck-question-editor" rows="4" style="width:100%; padding:5px; margin-bottom:10px;"></textarea>

            <div class="grid" style="margin-bottom: 10px; margin-top: 10px;">
                <div><label class="small" style="font-weight: bold;">Option A (Optional)</label><input type="text" name="new_opt_a" style="width:100%;"></div>
                <div><label class="small" style="font-weight: bold;">Option B (Optional)</label><input type="text" name="new_opt_b" style="width:100%;"></div>
                <div><label class="small" style="font-weight: bold;">Option C (Optional)</label><input type="text" name="new_opt_c" style="width:100%;"></div>
                <div><label class="small" style="font-weight: bold;">Option D (Optional)</label><input type="text" name="new_opt_d" style="width:100%;"></div>
            </div>

            <div class="grid" style="margin-bottom: 15px;">
                <div>
                    <label class="small" style="font-weight: bold;">Correct Option (Optional)</label>
                    <input type="text" name="new_correct_option" placeholder="e.g. A, B, C, or D" style="width:100%;">
                </div>
                <div>
                    <label class="small" style="font-weight: bold;">Answer Text (Optional)</label>
                    <input type="text" name="new_answer" placeholder="e.g. Brief model answer or solution" style="width:100%;">
                </div>
            </div>

            <div class="teacher-modal-actions" style="justify-content: flex-start; flex-wrap: wrap;">
                <button type="submit" name="add_new_question_to_bank" value="1" class="primary" onclick="return handleAddQuestionSubmit(event, this.form);">Save Question to Excel File</button>
                <?php if ($isCreatingNewBank): ?>
                    <button type="submit" name="cancel_create_bank" value="1" class="secondary" formnovalidate>Cancel New QB</button>
                <?php endif; ?>
                <button type="button" class="secondary" onclick="closeCreateQuestionModal();" style="margin-left:auto;">Close</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php if ($questions): ?>
<div id="filterModal" class="teacher-modal-overlay" role="dialog" aria-modal="true" aria-labelledby="filterModalTitle" onclick="closeFilterModal();">
    <div class="teacher-modal teacher-modal-wide" onclick="event.stopPropagation();">
        <div class="teacher-modal-header">
            <h3 id="filterModalTitle">Filter &amp; Search Questions</h3>
            <button type="button" class="teacher-modal-close" onclick="closeFilterModal();" aria-label="Close">&times;</button>
        </div>
        <form method="get" id="filter-form">
            <input type="hidden" name="bank" value="<?php echo h($selectedBank) ?>">

            <div style="display: flex; gap: 6px; margin-bottom: 12px; align-items: center;">
                <input type="text" name="search" id="search-input" value="<?php echo h($searchQuery) ?>" placeholder="Search Q.No, questions, categories..." style="flex:1; margin:0;" autocomplete="off">
                <a href="?bank=<?php echo urlencode($selectedBank) ?>&keep_basket=1" style="display:inline-block; font-size:14px; color:#fff; background:#2e7d32; border:1px solid #1b5e20; text-decoration:none; font-weight:bold; padding:6px 12px; border-radius:4px; white-space:nowrap; cursor:pointer;">REFRESH</a>
            </div>

            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap: 10px;">
                <div class="filter-group">
                    <label>Category:</label>
                    <select name="category" onchange="this.form.submit()">
                        <option>All</option>
                        <?php foreach ($categories as $v): ?><option <?php echo $v === $selectedCategory ? 'selected' : '' ?>><?php echo h($v) ?></option><?php endforeach; ?>
                    </select>
                </div>

                <div class="filter-group">
                    <label>Marks:</label>
                    <select name="marks" onchange="this.form.submit()">
                        <option>All</option>
                        <?php foreach ($marks as $v): ?><option <?php echo (string) $v === (string) $selectedMarks ? 'selected' : '' ?>><?php echo h($v) ?></option><?php endforeach; ?>
                    </select>
                </div>

                <div class="filter-group">
                    <label>Chapter:</label>
                    <select name="chapter" onchange="this.form.submit()">
                        <option>All</option>
                        <?php foreach ($chapters as $v): ?><option <?php echo $v === $selectedChapter ? 'selected' : '' ?>><?php echo h($v) ?></option><?php endforeach; ?>
                    </select>
                </div>

                <div class="filter-group">
                    <label>Difficulty:</label>
                    <select name="difficulty" onchange="this.form.submit()">
                        <option>All</option>
                        <?php foreach ($difficulties as $v): ?><option <?php echo $v === $selectedDifficulty ? 'selected' : '' ?>><?php echo h($v) ?></option><?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="teacher-modal-actions">
                <button type="submit" class="primary">Apply Search</button>
                <button type="button" class="secondary" onclick="closeFilterModal();">Close</button>
            </div>
        </form>
    </div>
</div>

<form id="bulk-form" method="post">
    <input type="hidden" name="csrf" value="<?php echo h($csrf) ?>">
</form>

<div class="bulk-action-bar">
    <div class="quick-search-wrap">
        <input type="text"
               id="quick-search-input"
               value="<?php echo h($searchQuery) ?>"
               placeholder="🔍 Quick search Q.No, question, chapter..."
               autocomplete="off"
               aria-label="Quick search in question bank">
        <button type="button"
                id="quick-search-clear"
                class="quick-search-clear"
                title="Clear search"
                aria-label="Clear search"
                style="<?php echo $searchQuery !== '' ? '' : 'display:none;' ?>"
                onclick="clearQuickSearch()">&times;</button>
    </div>
    <button form="bulk-form" name="bulk_add" class="primary bulk-action-btn">+ Add Selected</button>
</div>

<div class="table-responsive">
    <table id="available-questions-table" data-filters-cleared="<?php echo $locateClearedFilters ? '1' : '0' ?>" data-resolved-page="<?php echo (int) $page ?>">
    <tr>
        <th>
            <div>Question Details</div>
            <div class="stat available-stat-subtext" id="available-questions-stat">Showing <?php echo count($paginated) ?> of <?php echo $total ?> filtered questions</div>
        </th>
        <th style="width: 80px; text-align: center; vertical-align: bottom;">
            <div style="margin-bottom: 4px; font-size: 13px;">Select All</div>
            <input type="checkbox" id="select-all-bank" title="Select All">
        </th>
    </tr>
    <?php foreach ($paginated as $id => $q): ?>
    <tr id="bank-row-<?php echo $id ?>">
    <td>
        <?php if ((string) $editBankId === (string) $id): ?>
            <form method="post" style="margin:0;" id="edit-bank-form-<?php echo $id ?>" onsubmit="return handleBankEditSubmit(event, this);">
                <input type="hidden" name="csrf" value="<?php echo h($csrf) ?>">

                <div style="display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 8px;">
                    <div style="flex: 1; min-width: 100px;"><small>Category</small><input type="text" name="edited_bank_category" value="<?php echo h($q['Category']) ?>" style="width:100%;"></div>
                    <div style="flex: 1; min-width: 60px;"><small>Marks</small><input type="text" name="edited_bank_marks" value="<?php echo h($q['Marks']) ?>" style="width:100%;"></div>
                    <div style="flex: 1; min-width: 80px;"><small>Difficulty</small><input type="text" name="edited_bank_difficulty" value="<?php echo h($q['Difficulty']) ?>" style="width:100%;"></div>
                </div>

                <textarea name="edited_bank_question" id="edited_bank_question_<?php echo $id ?>" class="ck-question-editor" rows="4" style="width:100%; padding:5px; margin-bottom:5px;"><?php echo h(formatQuestionForEditor($q['Question'])) ?></textarea>
                <?php if ($q['OptionA'] !== '' || $q['OptionB'] !== '' || $q['OptionC'] !== '' || $q['OptionD'] !== '' || stripos($q['Category'], 'mcq') !== false): ?>
                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 5px; margin-bottom: 5px; margin-top: 8px;">
                        <div><small>Option A</small><input type="text" name="edited_bank_option_a" value="<?php echo h($q['OptionA']) ?>" style="width:100%;"></div>
                        <div><small>Option B</small><input type="text" name="edited_bank_option_b" value="<?php echo h($q['OptionB']) ?>" style="width:100%;"></div>
                        <div><small>Option C</small><input type="text" name="edited_bank_option_c" value="<?php echo h($q['OptionC']) ?>" style="width:100%;"></div>
                        <div><small>Option D</small><input type="text" name="edited_bank_option_d" value="<?php echo h($q['OptionD']) ?>" style="width:100%;"></div>
                    </div>
                <?php endif; ?>
                <div style="margin-top: 8px;">
                    <button type="submit"
                        class="success"
                        name="save_bank_edit"
                        value="<?php echo h($id) ?>"
                        onclick="rememberEditScrollPosition(); sessionStorage.setItem('availableQuestionFocusId', '<?php echo h($id) ?>');">
                    Save
                </button>
                    <button type="submit"
                        class="secondary"
                        name="cancel_bank_edit"
                        value="<?php echo h($id) ?>"
                        formnovalidate
                        onclick="this.form.dataset.cancelling='1'; rememberEditScrollPosition(); sessionStorage.setItem('availableQuestionFocusId', '<?php echo h($id) ?>');">
                    Cancel
                </button>
                </div>
            </form>
        <?php else: ?>
            <div style="margin-bottom: 8px; display: flex; flex-wrap: wrap; gap: 6px;">
                <span class="badge" style="background:#eeeeee; color:#333; border:1px solid #ccc; font-weight:bold;">Q.<?php echo h($q['QNo']) ?></span>
                <span class="badge chapter-inline-trigger"
                      style="background:#e3f2fd; color:#0d47a1; border:1px solid #bbdefb; cursor:pointer;"
                      title="Click to edit chapter"
                      onclick="toggleInlineChapterEdit('bank', '<?php echo h($id) ?>');"><?php echo h($q['Chapter']) ?></span>
                <form method="post" class="inline-chapter-form" id="inline-chapter-bank-<?php echo h($id) ?>" style="display:none; margin:0; align-items:center; gap:4px;">
                    <input type="hidden" name="csrf" value="<?php echo h($csrf) ?>">
                    <input type="text" name="edited_bank_chapter" value="<?php echo h($q['Chapter']) ?>" class="inline-chapter-input" data-qb-inline-key="Chapter" aria-label="Chapter" style="width:180px; padding:3px 6px;">
                    <button type="submit" class="success" name="save_bank_chapter" value="<?php echo h($id) ?>" style="padding:3px 7px; font-size:11px;">✓</button>
                    <button type="button" class="secondary" style="padding:3px 7px; font-size:11px;" onclick="toggleInlineChapterEdit('bank', '<?php echo h($id) ?>');">✕</button>
                </form>
                <?php foreach ([['Category', $q['Category']], ['Marks', $q['Marks']], ['Difficulty', $q['Difficulty']]] as $meta): ?>
                    <span class="badge inline-meta-trigger" title="Click to edit <?php echo h($meta[0]); ?>" onclick="toggleInlineMetaEdit('bank', '<?php echo h($id) ?>', '<?php echo h($meta[0]); ?>');"><?php echo ($meta[1] !== '' ? h($meta[1]) : 'Set ' . h($meta[0])) . ($meta[0] === 'Marks' && $meta[1] !== '' ? ' Marks' : ''); ?></span>
                    <form method="post" class="inline-meta-form" id="inline-meta-bank-<?php echo h($id) ?>-<?php echo strtolower($meta[0]); ?>" style="display:none; margin:0; align-items:center; gap:4px;">
                        <input type="hidden" name="csrf" value="<?php echo h($csrf) ?>">
                        <input type="hidden" name="meta_field" value="<?php echo h($meta[0]) ?>">
                        <?php if ($meta[0] === 'Marks'): ?>
                            <input type="number" name="edited_bank_meta" value="<?php echo h($meta[1]) ?>" class="inline-meta-input" data-qb-inline-key="Marks" aria-label="Marks" min="0.000001" step="any" inputmode="decimal" style="width:150px; padding:3px 6px;">
                        <?php else: ?>
                            <input type="text" name="edited_bank_meta" value="<?php echo h($meta[1]) ?>" class="inline-meta-input" data-qb-inline-key="<?php echo h($meta[0]) ?>" aria-label="<?php echo h($meta[0]) ?>" style="width:150px; padding:3px 6px;">
                        <?php endif; ?>
                        <button type="submit" class="success" name="save_bank_meta" value="<?php echo h($id) ?>" style="padding:3px 7px; font-size:11px;">✓</button>
                        <button type="button" class="secondary" style="padding:3px 7px; font-size:11px;" onclick="toggleInlineMetaEdit('bank', '<?php echo h($id) ?>', '<?php echo h($meta[0]); ?>');">✕</button>
                    </form>
                <?php endforeach; ?>
            </div>

            <div>
                <?php echo renderQuestionHtml($q['Question']) ?>
                <?php foreach (['A' => 'OptionA', 'B' => 'OptionB', 'C' => 'OptionC', 'D' => 'OptionD'] as $label => $key): ?>
                <?php if ($q[$key] !== ''): ?><br>&nbsp;&nbsp;<b>(<?php echo $label ?>)</b> <?php echo h($q[$key]) ?><?php endif; ?>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </td>
    <td style="text-align: center; vertical-align: top; background: #fafafa;">
        <div style="display: flex; flex-direction: column; align-items: center; gap: 8px;">
            <?php if (! isset($basket[$id])): ?>
                <input type="checkbox" name="bulk_ids[]" value="<?php echo $id ?>" form="bulk-form" class="bank-checkbox" style="transform: scale(1.3); margin: 4px 0;">
            <?php endif; ?>

            <form method="post" style="margin:0; width:100%;">
                <input type="hidden" name="csrf" value="<?php echo h($csrf) ?>">
                <?php if (isset($basket[$id])): ?>
                    <button class="danger" name="remove" value="<?php echo $id ?>" title="Remove" style="width:100%; padding: 6px 0;">-</button>
                <?php else: ?>
                    <button class="primary" name="add" value="<?php echo $id ?>" title="Add" style="width:100%; padding: 6px 0;">+</button>
                <?php endif; ?>
            </form>

            <?php if ((string) $editBankId !== (string) $id): ?>
                <button type="button"
                        class="edit"
                        data-id="<?php echo h($id) ?>"
                        data-qno="<?php echo h($q['QNo']) ?>"
                        data-category="<?php echo h($q['Category']) ?>"
                        data-marks="<?php echo h($q['Marks']) ?>"
                        data-difficulty="<?php echo h($q['Difficulty']) ?>"
                        data-question="<?php echo h(formatQuestionForEditor($q['Question'])) ?>"
                        data-opt-a="<?php echo h($q['OptionA']) ?>"
                        data-opt-b="<?php echo h($q['OptionB']) ?>"
                        data-opt-c="<?php echo h($q['OptionC']) ?>"
                        data-opt-d="<?php echo h($q['OptionD']) ?>"
                        style="width:100%; padding: 4px 0; font-size: 12px;"
                        onclick="openEditQuestionModal(this, 'bank');">
                    Edit
                </button>
            <?php endif; ?>
        </div>
    </td>
    </tr>
    <?php endforeach; ?>
    </table>
</div>

<div class="bulk-action-bar-end">
    <div style="display: flex; flex-wrap: wrap; justify-content: flex-end; gap: 8px; align-items: center; margin-left: auto; max-width: 100%;">
        <a href="#create-question" onclick="openCreateQuestionModal(); return false;" style="background: #d97706; color: #fff; text-decoration: none; padding: 6px 12px; border-radius: 4px; font-weight: bold; font-size: 14px; white-space: nowrap;">+ Create New Question</a>
        <button form="bulk-form" name="bulk_add" class="primary bulk-action-btn" style="margin-left: 0 !important;">+ Add Selected</button>
    </div>
</div>

<div class="pagination" id="available-questions-pagination">
    <?php if ($page > 1): ?>
        <a href="<?php echo $baseUrl ?>&page=1">&laquo; First</a>
        <a href="<?php echo $baseUrl ?>&page=<?php echo $page - 1 ?>">&lsaquo; Prev</a>
    <?php else: ?>
        <span class="disabled">&laquo; First</span>
        <span class="disabled">&lsaquo; Prev</span>
    <?php endif; ?>

    <span class="page-info">Page <?php echo $page ?> of <?php echo $totalPages ?></span>

    <?php if ($page < $totalPages): ?>
        <a href="<?php echo $baseUrl ?>&page=<?php echo $page + 1 ?>">Next &rsaquo;</a>
        <a href="<?php echo $baseUrl ?>&page=<?php echo $totalPages ?>">Last &raquo;</a>
    <?php else: ?>
        <span class="disabled">Next &rsaquo;</span>
        <span class="disabled">Last &raquo;</span>
    <?php endif; ?>
</div>
<?php endif; ?> <!-- CLOSE Available Questions Here -->

<?php if ($selectedBank !== '' || ! empty($basket)): ?>
<div id="basket-section" class="box theme-basket" style="margin-top:20px;">
<h2>
    <?php if (! empty($basket)): ?>
        <a href="#basket-blueprint-container" class="blueprint-title-link" onclick="const el = document.getElementById('basket-blueprint-container'); if (el) { el.scrollIntoView({ behavior: 'smooth', block: 'start' }); return false; }" title="Go to Basket Summary (Blueprint)">
            2. Selected Questions in Basket
            <span class="blueprint-jump-hint">↑ Blueprint</span>
        </a>
    <?php else: ?>
        2. Selected Questions in Basket
    <?php endif; ?>
</h2>

<form method="post" id="export-form">
    <input type="hidden" name="csrf" value="<?php echo h($csrf) ?>">
</form>

<form id="bulk-remove-form" method="post">
    <input type="hidden" name="csrf" value="<?php echo h($csrf) ?>">
</form>

<?php if ($basket): ?>

<?php
    $groupedBasket = [];
    foreach ($basket as $id => $q) {
    $sec                      = getSectionKey($q);
    $groupedBasket[$sec][$id] = $q;
    }

    uksort($groupedBasket, function ($a, $b) {
    $wA = getSectionOrder($a);
    $wB = getSectionOrder($b);
    if ($wA === $wB) {
        return strnatcmp($a, $b);
    }

    return $wA <=> $wB;
    });

    // Display the actual section order as Roman numerals: I, II, III...
    // while preserving the existing underlying numeric sort order and saved-paper compatibility.
    $sectionRomans     = [];
    $sectionRomanIndex = 0;
    foreach (array_keys($groupedBasket) as $sectionKeyForRoman) {
    $sectionRomans[$sectionKeyForRoman] = sectionOrderRoman($sectionRomanIndex++);
    }
?>

<div class="bulk-action-bar" style="justify-content: flex-end;">
    <button form="bulk-remove-form" name="bulk_remove" class="danger bulk-action-btn" onclick="return confirm('Remove selected questions from the basket?');">- Remove Selected</button>
</div>

<div class="table-responsive">
    <table id="selected-questions-table">
    <thead>
    <tr>
        <th style="text-align:left; vertical-align:middle;">Question Sections &amp; Details</th>
        <th style="width: 80px; text-align: center; vertical-align: bottom;">
            <div style="margin-bottom: 4px; font-size: 13px;">Select All</div>
            <input type="checkbox" id="select-all-basket" title="Select All Questions in Basket">
        </th>
    </tr>
    </thead>
    <?php foreach ($groupedBasket as $sectionKey => $groupQuestions):
            $hash           = md5($sectionKey);
            $currentOrder   = getSectionOrder($sectionKey);
            $currentRoman   = $sectionRomans[$sectionKey] ?? '';
            $currentHeading = getSectionHeading($sectionKey);
            // Collapsed by default; auto-expand only if actively editing a question inside this section
            $isExpanded = ($editingBasketId !== null && array_key_exists($editingBasketId, $groupQuestions));
    ?>
        <tbody class="basket-section-tbody" data-section-hash="<?php echo $hash ?>" data-force-expand="<?php echo $isExpanded ? '1' : '0' ?>">
        <tr class="basket-section-header" onclick="toggleBasketSection('<?php echo $hash ?>')">
            <th style="text-align:left; vertical-align:middle;">
                <div class="sec-header-bar">
                    <div class="sec-header-left">
                        <span class="sec-toggle-btn" id="sec-toggle-icon-<?php echo $hash ?>" title="Expand / Collapse Section"><?php echo $isExpanded ? '▾' : '▸' ?></span>
                        <span class="sec-order-badge" id="sec-letter-<?php echo $hash ?>" onclick="event.stopPropagation();" title="Section Sort Order">
                            <?php echo h($currentRoman) ?>
                        </span>
                        <input type="hidden"
                            name="section_order[<?php echo $hash ?>]"
                            value="<?php echo (int) $currentOrder ?>"
                            class="sec-order-input"
                            data-hash="<?php echo $hash ?>">
                        <span class="sec-sort-controls" onclick="event.stopPropagation();">
                            <button type="button" class="sec-sort-btn" title="Move section up" aria-label="Move section up" onclick="moveBasketSection('<?php echo $hash ?>', -1)">▲</button>
                            <button type="button" class="sec-sort-btn" title="Move section down" aria-label="Move section down" onclick="moveBasketSection('<?php echo $hash ?>', 1)">▼</button>
                        </span>
                        <span class="sec-meta-info">
                            <?php echo h(getSectionMarksSummary($groupQuestions)) ?>
                        </span>
                        <span class="sec-save-status" id="sec-save-status-<?php echo $hash ?>">✓ Saved</span>
                        <input type="text"
                            name="section_heading[<?php echo $hash ?>]"
                            value="<?php echo h($currentHeading) ?>"
                            form="export-form"
                            class="sec-heading-input"
                            data-hash="<?php echo $hash ?>"
                            onclick="event.stopPropagation();"
                            placeholder="Custom Section Heading"
                            title="Edit section heading (Auto-saved)">
                    </div>
                </div>
            </th>
            <th style="text-align:center; vertical-align:middle;" onclick="event.stopPropagation();">
                <input type="checkbox"
                    class="section-select-all"
                    data-hash="<?php echo $hash ?>"
                    title="Select all questions in this section"
                    style="transform: scale(1.25);">
            </th>
        </tr>
        <?php foreach ($groupQuestions as $id => $q): ?>
        <tr id="basket-row-<?php echo h($id) ?>" class="basket-q-row sec-rows-<?php echo $hash ?>" style="<?php echo $isExpanded ? '' : 'display:none;' ?>">
            <td>
                <?php if ((string) $editId === (string) $id): ?>
                    <form method="post" style="margin:0;">
                        <input type="hidden" name="csrf" value="<?php echo h($csrf) ?>">
                        <div style="display:flex; flex-wrap:wrap; gap:8px; margin-bottom:8px;">
                            <div style="flex:1; min-width:100px;"><small>Category</small><input type="text" name="edited_category" value="<?php echo h($q['Category']) ?>" style="width:100%;"></div>
                            <div style="flex:1; min-width:60px;"><small>Marks</small><input type="text" name="edited_marks" value="<?php echo h($q['Marks']) ?>" style="width:100%;"></div>
                            <div style="flex:1; min-width:80px;"><small>Difficulty</small><input type="text" name="edited_difficulty" value="<?php echo h($q['Difficulty']) ?>" style="width:100%;"></div>
                        </div>
                        <textarea id="basket-edit-question-<?php echo h($id) ?>"
                            name="edited_question"
                            class="ck-question-editor"
                            rows="4"
                            data-editor-context="selected-question"
                            style="width:100%; padding:5px; margin-bottom:5px;"><?php echo h($q['Question']) ?></textarea>
                        <?php if ($q['OptionA'] !== '' || $q['OptionB'] !== '' || $q['OptionC'] !== '' || $q['OptionD'] !== '' || stripos($q['Category'], 'mcq') !== false): ?>
                            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 5px; margin-bottom: 5px;">
                                <div><small>Option A</small><input type="text" name="edited_option_a" value="<?php echo h($q['OptionA']) ?>" style="width:100%;"></div>
                                <div><small>Option B</small><input type="text" name="edited_option_b" value="<?php echo h($q['OptionB']) ?>" style="width:100%;"></div>
                                <div><small>Option C</small><input type="text" name="edited_option_c" value="<?php echo h($q['OptionC']) ?>" style="width:100%;"></div>
                                <div><small>Option D</small><input type="text" name="edited_option_d" value="<?php echo h($q['OptionD']) ?>" style="width:100%;"></div>
                            </div>
                        <?php endif; ?>
                        <div style="margin-top: 8px;">
                            <button type="submit" class="success" name="save_edit" value="<?php echo h($id) ?>" onclick="rememberEditScrollPosition();">Save</button>
                            <button type="submit" class="secondary" name="cancel_edit" value="<?php echo h($id) ?>" onclick="rememberEditScrollPosition();">Cancel</button>
                        </div>
                    </form>
                <?php else: ?>
                    <div style="margin-bottom: 8px; display: flex; flex-wrap: wrap; gap: 6px;">
                        <?php $isBankLinked = (is_int($id) || (is_string($id) && ctype_digit((string) $id))) && isset($questions[(int) $id]); ?>
                        <?php if ($isBankLinked): ?>
                            <a href="?bank=<?php echo urlencode($selectedBank) ?>&keep_basket=1&locate_q=<?php echo (int) $id ?>"
                               class="badge q-bank-jump-link"
                               onclick="jumpToBankQuestion(<?php echo (int) $id ?>); return false;"
                               title="Go to Q.<?php echo h($q['QNo']) ?> in 1. Available Questions">Q.<?php echo h($q['QNo']) ?> &#8599;</a>
                        <?php else: ?>
                            <span class="badge" style="background:#eeeeee; color:#333; border:1px solid #ccc; font-weight:bold;" title="Not linked to a row in the active Question Bank">Q.<?php echo h($q['QNo']) ?></span>
                        <?php endif; ?>
                        <span class="badge" style="background:#e3f2fd; color:#0d47a1; border:1px solid #bbdefb;"><?php echo h($q['Chapter']) ?></span>
                        <span class="badge" style="background:#fff3e0; color:#e65100; border:1px solid #ffe0b2;"><?php echo h($q['Category']) ?></span>
                        <span class="badge" style="background:#e8f5e9; color:#1b5e20; border:1px solid #c8e6c9;"><?php echo h($q['Marks']) ?> Marks</span>
                        <?php if ($q['Difficulty'] !== ''): ?>
                            <span class="badge" style="background:#f3e5f5; color:#4a148c; border:1px solid #e1bee7;"><?php echo h($q['Difficulty']) ?></span>
                        <?php endif; ?>
                    </div>

                    <div>
                        <?php echo renderQuestionHtml($q['Question']) ?>
                        <?php foreach (['A' => 'OptionA', 'B' => 'OptionB', 'C' => 'OptionC', 'D' => 'OptionD'] as $label => $key): ?>
                        <?php if ($q[$key] !== ''): ?><br>&nbsp;&nbsp;<b>(<?php echo $label ?>)</b> <?php echo h($q[$key]) ?><?php endif; ?>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </td>
            <td style="text-align: center; vertical-align: top; background: #fafafa;">
                <div style="display: flex; flex-direction: column; align-items: center; gap: 8px;">
                    <input type="checkbox" name="basket_ids[]" value="<?php echo h($id) ?>" form="bulk-remove-form" class="basket-checkbox sec-cb-<?php echo $hash ?>" data-hash="<?php echo $hash ?>" style="transform: scale(1.3); margin: 4px 0;">

                    <form method="post" style="margin:0; width:100%;">
                        <input type="hidden" name="csrf" value="<?php echo h($csrf) ?>">
                        <button class="danger" name="remove" value="<?php echo $id ?>" title="Remove" style="width:100%; padding: 6px 0;">-</button>
                    </form>

                    <?php if (canEditBasketQuestions() && (string) $editId !== (string) $id): ?>
                        <button type="button"
                                class="edit"
                                data-id="<?php echo h($id) ?>"
                                data-qno="<?php echo h($q['QNo']) ?>"
                                data-category="<?php echo h($q['Category']) ?>"
                                data-marks="<?php echo h($q['Marks']) ?>"
                                data-difficulty="<?php echo h($q['Difficulty']) ?>"
                                data-question="<?php echo h(formatQuestionForEditor($q['Question'])) ?>"
                                data-opt-a="<?php echo h($q['OptionA']) ?>"
                                data-opt-b="<?php echo h($q['OptionB']) ?>"
                                data-opt-c="<?php echo h($q['OptionC']) ?>"
                                data-opt-d="<?php echo h($q['OptionD']) ?>"
                                style="width:100%; padding: 4px 0; font-size: 12px;"
                                onclick="openEditQuestionModal(this, 'basket');">Edit</button>
                    <?php endif; ?>
                </div>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    <?php endforeach; ?>
    </table>
</div>

<div class="bulk-action-bar-end">
    <button form="bulk-remove-form" name="bulk_remove" class="danger bulk-action-btn" onclick="return confirm('Remove selected questions from the basket?');">- Remove Selected</button>
</div>

<?php else: ?>
<p>No questions selected. Use <b>+</b> above to add questions to the basket.</p>
<?php endif; ?>
</div>
<?php endif; ?> <!-- CLOSE BASKET -->

<?php if (! empty($basket)):
    $docSchool  = strtoupper((string) ($_SESSION['doc_config']['school_name'] ?? SCHOOL_NAME));
    $docTitle   = strtoupper((string) ($_SESSION['doc_config']['paper_title'] ?? 'QUESTION PAPER'));
    $docClass   = strtoupper((string) ($_SESSION['doc_config']['class_name'] ?? ''));
    $docSubject = strtoupper((string) ($_SESSION['doc_config']['subject_name'] ?? ''));
    // Feature 2 Context
    $docFont = $_SESSION['doc_config']['doc_font'] ?? 'Cambria';
?>
<div id="preview-section" class="box theme-preview" style="margin-top:20px;">
    <h2>3. Document Preview &amp; Generate</h2>

    <div id="doc-preview-container" class="doc-preview-container" tabindex="-1" style="outline:none;">
        <!-- FEATURE 2: Applied inline font to dynamically match dropdown selection -->
        <div class="doc-preview-page" id="doc_preview_block" style="font-family: '<?php echo h($docFont) ?>', sans-serif;">
            <div class="doc-preview-header">
                <div class="doc-preview-school" id="preview_school_name"><?php echo strtoupper(h($docSchool)) ?></div>
                <div class="doc-preview-title" id="preview_paper_title"><?php echo strtoupper(h($docTitle)) ?></div>
            </div>

            <div class="doc-preview-meta document-meta-preview" id="preview_meta_box">
                <span id="preview_class_name">Class: <?php echo h($docClass) ?></span>
                <span id="preview_subject_name">Subject: <?php echo h($docSubject) ?></span>
                <span id="preview_qs_marks"><?php echo h($grandTotalQs . " Qs / " . $grandTotalMarks . " Marks") ?></span>
            </div>

            <div id="doc_preview_questions_body">
            <?php
                    $previewQIndex       = 1;
                    $previewSectionIndex = 0;
                    foreach ($groupedBasket as $sectionKey => $groupQuestions):
                        $hash                = md5($sectionKey);
                        $previewSectionRoman = sectionOrderRoman($previewSectionIndex++);
                        $previewMarksSummary = getSectionMarksSummary($groupQuestions);
            ?>
                <div class="doc-preview-category" id="preview_heading_<?php echo $hash ?>" data-section-roman="<?php echo h($previewSectionRoman) ?>">
                    <?php echo h($previewSectionRoman . '. ' . getSectionHeading($sectionKey) . ' ' . $previewMarksSummary) ?>
                </div>

                <?php foreach ($groupQuestions as $q): ?>
                    <div class="doc-preview-q">
                        <div class="doc-preview-qno"><?php echo $previewQIndex++ ?>.</div>
                        <div class="doc-preview-text">
                            <?php echo renderQuestionHtml($q['Question']) ?>

                            <?php if ($q['OptionA'] !== '' || $q['OptionB'] !== '' || $q['OptionC'] !== '' || $q['OptionD'] !== ''):
                                            $optA   = trim($q['OptionA']);
                                            $optB   = trim($q['OptionB']);
                                            $optC   = trim($q['OptionC']);
                                            $optD   = trim($q['OptionD']);
                                            $optionLengths = array_map(
                                                fn($option) => function_exists('mb_strlen') ? mb_strlen($option, 'UTF-8') : strlen($option),
                                                [$optA, $optB, $optC, $optD]
                                            );
                                            $maxLen = max($optionLengths);
                            ?>
                                <div class="doc-preview-options">
                                    <?php if ($maxLen <= 22): ?>
                                        <div class="doc-preview-option-row-1">
                                            <span>(A) <?php echo h($optA) ?></span>
                                            <span>(B) <?php echo h($optB) ?></span>
                                            <span>(C) <?php echo h($optC) ?></span>
                                            <span>(D) <?php echo h($optD) ?></span>
                                        </div>
                                    <?php else: ?>
                                        <div class="doc-preview-option-row-2">
                                            <span>(A) <?php echo h($optA) ?></span>
                                            <span>(B) <?php echo h($optB) ?></span>
                                            <span>(C) <?php echo h($optC) ?></span>
                                            <span>(D) <?php echo h($optD) ?></span>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endforeach; ?>
            </div>
        </div>
    </div>

    <script>
    (function () {
        const container = document.getElementById('doc-preview-container');
        const page = document.getElementById('doc_preview_block');
        if (!container || !page) return;

        let resizeFrame = 0;
        function fitPreviewPage() {
            resizeFrame = 0;
            const styles = getComputedStyle(container);
            const horizontalPadding = parseFloat(styles.paddingLeft) + parseFloat(styles.paddingRight);
            const availableWidth = container.clientWidth - horizontalPadding;
            const pageWidth = parseFloat(getComputedStyle(page).getPropertyValue('--doc-preview-page-width'));
            if (availableWidth > 0 && pageWidth > 0) {
                page.style.zoom = String(Math.min(1, availableWidth / pageWidth));
            }
        }

        function schedulePreviewFit() {
            if (!resizeFrame) {
                resizeFrame = requestAnimationFrame(fitPreviewPage);
            }
        }

        schedulePreviewFit();
        if ('ResizeObserver' in window) {
            new ResizeObserver(schedulePreviewFit).observe(container);
        } else {
            window.addEventListener('resize', schedulePreviewFit);
        }
    })();
    </script>

    <div style="margin-top: 16px; margin-bottom: 16px;">
        <label style="display:block; font-weight:bold; margin-bottom: 5px;">Document Configuration:</label>
        <div class="grid">
            <input type="text" id="input_school_name" name="school_name" value="<?php echo h($docSchool) ?>" placeholder="School name" form="export-form" style="text-transform:uppercase;">
            <input type="text" id="input_paper_title" name="paper_title" value="<?php echo h($docTitle) ?>" placeholder="Paper title" form="export-form" style="text-transform:uppercase;">
            <div class="document-meta-fields">
                <div><label for="input_class_name">Class:</label><input type="text" id="input_class_name" name="class_name" value="<?php echo h($docClass) ?>" placeholder="Eg: 10th Std" form="export-form" style="text-transform:uppercase;"></div>
                <div><label for="input_subject_name">Subject:</label><input type="text" id="input_subject_name" name="subject_name" value="<?php echo h($docSubject) ?>" placeholder="Eg: English" form="export-form" style="text-transform:uppercase;"></div>
            </div>

            <!-- FEATURE 2: Font Support Dropdown -->
            <select name="doc_font" id="input_doc_font" form="export-form">
                <option value="Cambria" <?php echo $docFont === 'Cambria' ? 'selected' : '' ?>>Cambria</option>
                <option value="Arial" <?php echo $docFont === 'Arial' ? 'selected' : '' ?>>Arial</option>
                <option value="Tunga" <?php echo $docFont === 'Tunga' ? 'selected' : '' ?>>Tunga (Kannada)</option>
                <option value="Nudi 01 e" <?php echo $docFont === 'Nudi 01 e' ? 'selected' : '' ?>>Nudi (Kannada)</option>
                <option value="Arial Unicode MS" <?php echo $docFont === 'Arial Unicode MS' ? 'selected' : '' ?>>Arial Unicode MS</option>
            </select>
        </div>
    </div>

    <div style="display:flex; flex-wrap:wrap; gap:10px;">
        <button type="button" class="success" style="font-size: 16px; padding: 8px 16px; background-color: #28a745;" onclick="openSaveModal()">💾 Save Question Paper</button>
        <button class="primary" name="export" form="export-form" style="font-size: 16px; padding: 8px 16px;">⬇ Generate Word DOCX</button>
        <!-- FEATURE 1: Answer Key Trigger -->
        <button class="primary" name="export_answers" form="export-form" style="font-size: 16px; padding: 8px 16px; background-color: #0056b3;">⬇ Generate Answer Key</button>
        <!-- FEATURE 4: Direct Print Trigger -->
        <button type="button" id="print-preview-btn" class="print-preview-btn" style="font-size: 16px; padding: 8px 16px;" onclick="window.print()">🖨️ Print Preview</button>
        <button class="clear-basket-btn" name="clear_basket" form="export-form" formnovalidate style="font-size: 16px; padding: 8px 16px;" onclick="clearExpandedSectionsMemory()">Clear Basket</button>
    </div>
</div>
<?php endif; ?>

<div id="importCreateBankModal" class="teacher-modal-overlay" role="dialog" aria-modal="true" aria-labelledby="importCreateBankTitle" onclick="closeImportBankModal();">
    <div class="teacher-modal" onclick="event.stopPropagation();">
        <div class="teacher-modal-header">
            <h3 id="importCreateBankTitle"><?php echo isAdmin() ? 'Add/Create Question Bank' : 'Create Question Bank' ?></h3>
            <button type="button" class="teacher-modal-close" onclick="closeImportBankModal();" aria-label="Close">&times;</button>
        </div>
        <?php if (isAdmin()): ?>
        <p class="small" style="margin-top:0;">Importing for: <b><?php echo h($activeOwner['display_name']) ?></b> — <?php echo h($activeOwner['subject']) ?></p>
        <p class="small">Required: <b>QNo, Chapter, Category, Question, Marks</b></p>
        <div style="display:flex; flex-direction:column; gap:10px;">
            <form method="post" enctype="multipart/form-data" id="import-bank-form" style="margin:0;">
                <input type="hidden" name="csrf" value="<?php echo h($csrf) ?>">
                <input type="hidden" name="import_bank" value="1">
                <input type="hidden" name="owner" value="<?php echo (int) $activeOwnerId ?>">
                <input type="file" name="question_bank" id="question_bank_file" accept=".xlsx" required style="display:none;" onchange="handleImportFileSelection(this)">
                <button type="button" class="primary" id="import-bank-btn" onclick="document.getElementById('question_bank_file').click()" style="width:100%; padding:8px 12px;">📂 Import XLSX</button>
            </form>
            <form method="post" id="create-new-qb-form" style="margin:0;">
                <input type="hidden" name="csrf" value="<?php echo h($csrf) ?>">
                <input type="hidden" name="start_create_bank" value="1">
                <input type="hidden" name="owner" value="<?php echo (int) $activeOwnerId ?>">
                <button type="submit" class="success" id="create-new-qb-btn" onclick="return handleCreateNewBankClick(event);" style="width:100%; padding:8px 12px;">➕ Create New Question Bank</button>
            </form>
        </div>
        <?php else: ?>
        <p class="small" style="margin-top:0;">Workspace: <b><?php echo h($activeOwner['display_name']) ?></b> — <?php echo h($activeOwner['subject']) ?></p>
        <p class="small">Start a new Question Bank using the built-in template.</p>
        <form method="post" id="create-new-qb-form" style="margin: 0;">
            <input type="hidden" name="csrf" value="<?php echo h($csrf) ?>">
            <input type="hidden" name="start_create_bank" value="1">
            <button type="submit" class="success" id="create-new-qb-btn" onclick="return handleCreateNewBankClick(event);" style="width:100%; padding:8px 12px;">➕ Create New Question Bank</button>
        </form>
        <?php endif; ?>
        <div class="teacher-modal-actions">
            <button type="button" class="secondary" onclick="closeImportBankModal();">Close</button>
        </div>
    </div>
</div>

<div id="editQuestionModal" class="teacher-modal-overlay" role="dialog" aria-modal="true" aria-labelledby="editQuestionTitle" onclick="closeEditQuestionModal();">
    <div class="teacher-modal teacher-modal-wide" onclick="event.stopPropagation();">
        <div class="teacher-modal-header">
            <h3 id="editQuestionTitle">Edit Question</h3>
            <button type="button" class="teacher-modal-close" onclick="closeEditQuestionModal();" aria-label="Close">&times;</button>
        </div>
        <form method="post" id="editQuestionForm" onsubmit="return handleEditModalSubmit(event, this);">
            <input type="hidden" name="csrf" value="<?php echo h($csrf) ?>">
            <div style="display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 10px;">
                <div style="flex: 1; min-width: 120px;">
                    <label for="modal_edit_category" class="small" style="font-weight:bold; display:block; margin-bottom:3px;">Category</label>
                    <input type="text" name="edited_bank_category" id="modal_edit_category" style="width:100%;">
                </div>
                <div style="flex: 1; min-width: 80px;">
                    <label for="modal_edit_marks" class="small" style="font-weight:bold; display:block; margin-bottom:3px;">Marks</label>
                    <input type="text" name="edited_bank_marks" id="modal_edit_marks" style="width:100%;">
                </div>
                <div style="flex: 1; min-width: 100px;">
                    <label for="modal_edit_difficulty" class="small" style="font-weight:bold; display:block; margin-bottom:3px;">Difficulty</label>
                    <input type="text" name="edited_bank_difficulty" id="modal_edit_difficulty" style="width:100%;">
                </div>
            </div>

            <label for="modal_edit_question" class="small" style="font-weight:bold; display:block; margin-bottom:4px;">Question Text</label>
            <textarea name="edited_bank_question" id="modal_edit_question" class="ck-question-editor" rows="4" style="width:100%; padding:5px; margin-bottom:8px;"></textarea>

            <div id="modal_edit_options_grid" style="display: grid; grid-template-columns: 1fr 1fr; gap: 8px; margin-top: 8px; margin-bottom: 8px;">
                <div><label for="modal_edit_opt_a" class="small" style="font-weight:bold; display:block; margin-bottom:2px;">Option A</label><input type="text" name="edited_bank_option_a" id="modal_edit_opt_a" style="width:100%;"></div>
                <div><label for="modal_edit_opt_b" class="small" style="font-weight:bold; display:block; margin-bottom:2px;">Option B</label><input type="text" name="edited_bank_option_b" id="modal_edit_opt_b" style="width:100%;"></div>
                <div><label for="modal_edit_opt_c" class="small" style="font-weight:bold; display:block; margin-bottom:2px;">Option C</label><input type="text" name="edited_bank_option_c" id="modal_edit_opt_c" style="width:100%;"></div>
                <div><label for="modal_edit_opt_d" class="small" style="font-weight:bold; display:block; margin-bottom:2px;">Option D</label><input type="text" name="edited_bank_option_d" id="modal_edit_opt_d" style="width:100%;"></div>
            </div>

            <div class="teacher-modal-actions">
                <button type="button" class="secondary" onclick="closeEditQuestionModal();">Cancel</button>
                <button type="submit" id="modal_edit_save_btn" class="success" name="save_bank_edit" value="">Save</button>
            </div>
        </form>
    </div>
</div>

<!-- Save New Question Bank (.xlsx) Modal (Triggered when saving the 1st question of a new QB) -->
<div id="saveNewBankModal" class="modal-overlay">
    <div class="modal-content">
        <h3 style="margin-top:0; color:#0e7490;">💾 Save New Question Bank (.xlsx)</h3>
        <p class="small" style="margin-bottom:12px;">
            Enter a filename for your new Excel Question Bank (without <code>.xlsx</code> extension). Your first question and the template headers will be saved into this file.
        </p>
        <input type="text" id="newBankFileNameInput" placeholder="e.g. Class10_Science_QB" style="width:100%; margin-bottom:15px; padding:8px; font-size:15px;">
        <div style="display:flex; justify-content:flex-end; gap:10px;">
            <button type="button" class="secondary" onclick="document.getElementById('saveNewBankModal').style.display='none'">Cancel</button>
            <button type="button" class="success" onclick="confirmSaveNewBankAndSubmit()">Save XLSX &amp; Add Question</button>
        </div>
    </div>
</div>

<!-- Save JSON Modal -->
<div id="saveModal" class="modal-overlay">
    <div class="modal-content">
        <h3 style="margin-top:0;">Save Question Paper</h3>
        <p class="small" style="margin-bottom:15px;">Enter a filename for the Question Paper (without extension).</p>
        <input type="text" id="customFileNameInput" placeholder="e.g. Science_Midterm_Class10" style="width:100%; margin-bottom:15px; padding:8px; font-size:15px;">
        <div style="display:flex; justify-content:flex-end; gap:10px;">
            <button type="button" class="secondary" onclick="closeSaveModal()">Cancel</button>
            <button type="button" class="success" onclick="processSave()">Save Paper</button>
        </div>
    </div>
</div>
<input type="hidden" name="custom_filename" id="hiddenCustomFilename" form="export-form">
<input type="hidden" name="after_save_action" id="hiddenAfterSaveAction" value="" form="export-form">
<input type="hidden" name="after_save_target" id="hiddenAfterSaveTarget" value="" form="export-form">
<input type="hidden" name="save_target_path" id="hiddenSaveTargetPath" value="" form="export-form">

<!-- Unsaved Basket Confirmation Modal (for Switching QB, Loading Saved QP, or Creating New QB) -->
<div id="unsavedBasketModal" class="modal-overlay">
    <div class="modal-content" style="width: 450px;">
        <h3 style="margin-top:0; color:#c62828;">⚠️️ Unsaved Questions in Basket</h3>
        <p id="unsavedBasketMessage" style="font-size:14px; line-height:1.45; margin-bottom:18px;">
            You currently have <b><?php echo count($basket) ?> question(s)</b> in your basket. Continuing will clear your current basket. Would you like to save your current Question Paper first?
        </p>
        <div style="display:flex; justify-content:flex-end; gap:8px; flex-wrap:wrap;">
            <button type="button" class="secondary" onclick="cancelUnsavedAction()">Cancel</button>
            <button type="button" class="danger" id="btnDiscardAndContinue" onclick="discardAndContinueAction()">🗑 Discard & Continue</button>
            <button type="button" class="success" id="btnSaveAndContinue" onclick="saveAndContinueAction()">💾 Save & Continue</button>
        </div>
    </div>
</div>

<div id="loadingOverlay" class="loading-overlay" role="status" aria-live="polite">
    <div class="loading-box">
        <div class="loading-hourglass">⏳</div>
        <div id="loadingMessage" style="font-weight:bold; font-size:16px; color:#1e293b;">Loading Question Paper...</div>
        <div class="small" style="margin-top:4px; color:#64748b;">Please wait...</div>
    </div>
</div>

<div class="footer">
    <strong>Question Paper Generator</strong> <?php echo h(APP_VERSION) ?> &nbsp;|&nbsp; &copy; <?php echo date('Y') ?> <?php echo h(SCHOOL_NAME) ?>. All rights reserved.<br>
    <span style="color: #888; font-size: 12px; margin-top: 5px; display: inline-block;"><?php echo h(ADDRESS) ?>, <?php echo h(CITY_NAME) ?></span>
</div>

<script>
const basketCount = <?php echo count($basket) ?>;
const activeSelectedBank = <?php echo json_encode($selectedBank) ?>;
const csrfTokenValue = <?php echo json_encode($csrf) ?>;
const loadedPaperPath = <?php echo json_encode((string) ($_SESSION['loaded_paper_path'] ?? '')) ?>;
const EXPANDED_SECTIONS_KEY = 'qpg_expanded_basket_sections';
let pendingUnsavedAction = null; // 'switch_bank', 'load_paper', or 'create_new_qb'
let pendingUnsavedTarget = null;

// --- CKEDITOR 5 MANAGEMENT FOR QUESTION EDITORS ---
window.ckEditorsMap = new Map();

function initCkEditors() {
    if (typeof ClassicEditor === 'undefined') return;
    document.querySelectorAll('textarea.ck-question-editor').forEach(textarea => {
        if (textarea.dataset.ckInitialized === '1') return;
        textarea.dataset.ckInitialized = '1';
        ClassicEditor.create(textarea, {
            toolbar: [
                'heading', '|', 'bold', 'italic', 'underline', 'strikethrough',
                'link',
                'bulletedList', 'numberedList', '|', 'outdent', 'indent',
                'insertTable', 'blockQuote', 'undo', 'redo'
            ]
        }).then(editor => {
            window.ckEditorsMap.set(textarea, editor);
            editor.model.document.on('change:data', () => { textarea.value = editor.getData(); });
            textarea.value = editor.getData();
        }).catch(err => {
            console.error('CKEditor initialization error:', err);
            textarea.dataset.ckInitialized = '0';
        });
    });
}

function syncAllCkEditors() {
    window.ckEditorsMap.forEach((editor, textarea) => {
        if (textarea && document.body.contains(textarea)) {
            textarea.value = editor.getData();
        }
    });
}

function isHtmlContentEmpty(html) {
    if (!html) return true;
    const temp = document.createElement('div');
    temp.innerHTML = html;
    const text = (temp.textContent || temp.innerText || '').replace(/\u00A0/g, ' ').trim();
    return text === '' && !temp.querySelector('img, table');
}

function focusCkEditorForTextarea(textarea, attempt = 0) {
    if (!textarea) return;
    const editor = window.ckEditorsMap.get(textarea);
    if (editor && editor.editing && editor.editing.view) {
        editor.editing.view.focus();
        return;
    }
    if (attempt < 20) {
        setTimeout(() => focusCkEditorForTextarea(textarea, attempt + 1), 75);
    } else {
        textarea.focus({ preventScroll: true });
        try { textarea.setSelectionRange(textarea.value.length, textarea.value.length); } catch (e) {}
    }
}

// --- SINGLE-BUTTON XLSX IMPORT ---
function handleImportFileSelection(fileInput) {
    if (!fileInput || !fileInput.files || !fileInput.files.length) return;
    const btn = document.getElementById('import-bank-btn');
    if (btn) {
        btn.innerText = '⏳ Importing XLSX...';
        btn.disabled = true;
    }
    clearExpandedSectionsMemory();
    if (typeof showLoadingOverlay === 'function') {
        showLoadingOverlay('Importing Question Bank...');
    }
    fileInput.form.submit();
}

// --- CREATE NEW QUESTION BANK WORKFLOW ---
function handleCreateNewBankClick(event) {
    if (basketCount > 0) {
        event.preventDefault();
        pendingUnsavedAction = 'create_new_qb';
        pendingUnsavedTarget = '';
        const msgEl = document.getElementById('unsavedBasketMessage');
        if (msgEl) {
            msgEl.innerHTML = `You currently have <b>${basketCount} question(s)</b> in your basket. Creating a new Question Bank will clear the basket. Would you like to save your current Question Paper first?`;
        }
        document.getElementById('btnDiscardAndContinue').innerText = '🗑 Discard & Create QB';
        document.getElementById('btnSaveAndContinue').innerText = '💾 Save & Create QB';
        document.getElementById('unsavedBasketModal').style.display = 'flex';
        return false;
    }
    clearExpandedSectionsMemory();
    if (typeof showLoadingOverlay === 'function') {
        showLoadingOverlay('Preparing New Question Bank...');
    }
    return true;
}

// --- DYNAMIC XLSX VALUE AUTOCOMPLETE FOR NEW QUESTIONS ---
(function initNewQuestionXlsxAutocomplete() {
    // Autocomplete is intentionally limited to these four XLSX-backed fields.
    // Free-text fields such as Q.No, Question Text, Options, Correct Option and
    // Answer Text are left untouched.
    const fieldConfig = [
        { selector: 'input[name="new_difficulty"]', key: 'Difficulty' },
        { selector: 'input[name="new_chapter"]', key: 'Chapter' },
        { selector: 'input[name="new_category"]', key: 'Category' },
        { selector: 'input[name="new_marks"]', key: 'Marks' }
    ];

    const rows = Array.isArray(newQuestionAutocompleteRows) ? newQuestionAutocompleteRows : [];

    function normalise(value) {
        return String(value ?? '').trim().toLocaleLowerCase();
    }

    function uniqueValues(key) {
        const seen = new Set();
        const values = [];
        // Category is intentionally NOT dependent on Chapter or Marks.
        // Always build the Category suggestions from every row in the
        // currently loaded XLSX question bank.
        rows.forEach(row => {
            const value = String(row[key] ?? '').trim();
            if (!value) return;
            const compare = normalise(value);
            if (!seen.has(compare)) {
                seen.add(compare);
                values.push(value);
            }
        });

        return values;
    }

    function closeAll(except) {
        document.querySelectorAll('.qb-autocomplete-list').forEach(list => {
            if (list !== except) list.style.display = 'none';
        });
    }

    function chooseItem(input, value) {
        input.value = value;
        input.dispatchEvent(new Event('input', { bubbles: true }));
        input.dispatchEvent(new Event('change', { bubbles: true }));
        const list = input.parentElement.querySelector('.qb-autocomplete-list');
        if (list) list.style.display = 'none';
    }

    function renderSuggestions(input, key, forceOpen) {
        const list = input.parentElement.querySelector('.qb-autocomplete-list');
        if (!list) return;

        const query = normalise(input.value);
        const allValues = uniqueValues(key);
        const filtered = allValues.filter(value => normalise(value).includes(query));

        list.innerHTML = '';
        if (!filtered.length) {
            list.style.display = 'none';
            return;
        }

        filtered.slice(0, 50).forEach(value => {
            const item = document.createElement('div');
            item.className = 'qb-autocomplete-item';
            item.textContent = value;
            item.dataset.value = value;
            item.addEventListener('mousedown', function(e) {
                e.preventDefault();
                chooseItem(input, value);
            });
            list.appendChild(item);
        });

        list.style.display = 'block';
    }

    function initField(input, key) {
        if (!input || input.dataset.qbAutocomplete === '1') return;
        input.dataset.qbAutocomplete = '1';
        input.setAttribute('autocomplete', 'off');

        const wrap = document.createElement('div');
        wrap.className = 'qb-autocomplete-wrap';
        input.parentNode.insertBefore(wrap, input);
        wrap.appendChild(input);

        const list = document.createElement('div');
        list.className = 'qb-autocomplete-list';
        list.setAttribute('role', 'listbox');
        wrap.appendChild(list);

        input.addEventListener('focus', function() {
            closeAll(list);
            renderSuggestions(input, key, true);
        });

        input.addEventListener('input', function() {
            closeAll(list);
            renderSuggestions(input, key, true);
        });

        input.addEventListener('keydown', function(e) {
            if (list.style.display === 'none') return;
            const items = Array.from(list.querySelectorAll('.qb-autocomplete-item'));
            if (!items.length) {
                if (e.key === 'Escape') list.style.display = 'none';
                return;
            }

            let activeIndex = items.findIndex(item => item.classList.contains('active'));
            if (e.key === 'ArrowDown') {
                e.preventDefault();
                activeIndex = (activeIndex + 1) % items.length;
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                activeIndex = activeIndex <= 0 ? items.length - 1 : activeIndex - 1;
            } else if (e.key === 'Enter' && activeIndex >= 0) {
                e.preventDefault();
                chooseItem(input, items[activeIndex].dataset.value || items[activeIndex].textContent);
                return;
            } else if (e.key === 'Escape') {
                list.style.display = 'none';
                return;
            } else {
                return;
            }

            items.forEach(item => item.classList.remove('active'));
            if (activeIndex >= 0) {
                items[activeIndex].classList.add('active');
                items[activeIndex].scrollIntoView({ block: 'nearest' });
            }
        });

        input.addEventListener('blur', function() {
            setTimeout(() => { list.style.display = 'none'; }, 120);
        });
    }

    function init() {
        fieldConfig.forEach(config => {
            document.querySelectorAll(config.selector).forEach(input => initField(input, config.key));
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init, { once: true });
    } else {
        init();
    }
})();

// --- INLINE EDITING FOR AVAILABLE QUESTIONS ---
// These controls edit the loaded question-bank XLSX.  Keep the basket inline
// editing flow separate; these functions target only the Available Questions table.
(function initAvailableQuestionInlineEditing() {
    function closeAllInlineEditors() {
        document.querySelectorAll('#available-questions-table .inline-meta-form, #available-questions-table .inline-chapter-form').forEach(function(form) {
            // Closing an inline editor without submitting is always a discard.
            // Restore the value that was present when this editor was opened.
            const input = form.querySelector('.inline-meta-input, .inline-chapter-input');
            if (input && input.dataset.inlineOriginalValue !== undefined) {
                input.value = input.dataset.inlineOriginalValue;
            }
            form.style.display = 'none';
        });
        document.querySelectorAll('#available-questions-table .inline-meta-trigger, #available-questions-table .chapter-inline-trigger').forEach(function(trigger) {
            trigger.style.display = '';
        });
    }

    function rememberInlineOriginalValue(form) {
        if (!form) return;
        const input = form.querySelector('.inline-meta-input, .inline-chapter-input');
        if (input) input.dataset.inlineOriginalValue = input.value;
    }

    function focusEditor(form) {
        if (!form) return;
        const input = form.querySelector('input[type="text"]:not([type="hidden"])');
        if (!input) return;
        requestAnimationFrame(function() {
            input.focus();
            input.select();
        });
    }

    window.toggleInlineChapterEdit = function(scope, id) {
        // Only Available Questions uses the inline bank editor.
        if (scope !== 'bank') return;

        const form = document.getElementById('inline-chapter-bank-' + id);
        const trigger = document.querySelector('#bank-row-' + id + ' .chapter-inline-trigger');
        if (!form) return;

        const opening = form.style.display === 'none' || form.style.display === '';
        closeAllInlineEditors();

        if (opening) {
            rememberInlineOriginalValue(form);
            form.style.display = 'inline-flex';
            if (trigger) trigger.style.display = 'none';
            focusEditor(form);
        }
    };

    window.toggleInlineMetaEdit = function(scope, id, field) {
        // Only Available Questions uses the inline bank editor.
        if (scope !== 'bank') return;

        const fieldSlug = String(field || '').toLowerCase();
        const form = document.getElementById('inline-meta-bank-' + id + '-' + fieldSlug);
        const row = document.getElementById('bank-row-' + id);
        if (!form || !row) return;

        const opening = form.style.display === 'none' || form.style.display === '';
        closeAllInlineEditors();

        if (opening) {
            rememberInlineOriginalValue(form);
            form.style.display = 'inline-flex';
            const trigger = Array.from(row.querySelectorAll('.inline-meta-trigger')).find(function(el) {
                const onclick = el.getAttribute('onclick') || '';
                return onclick.indexOf("'" + field + "'") !== -1 || onclick.indexOf('"' + field + '"') !== -1;
            });
            if (trigger) trigger.style.display = 'none';
            focusEditor(form);
        }
    };

    // Clicking or moving focus outside the active editor is an implicit cancel.
    // The value is restored by closeAllInlineEditors(); only the ✓ submit button saves.
    document.addEventListener('pointerdown', function(e) {
        const target = e.target;
        const openForm = document.querySelector('#available-questions-table .inline-meta-form[style*="display: inline-flex"], #available-questions-table .inline-chapter-form[style*="display: inline-flex"]');
        if (!openForm || openForm.contains(target)) return;
        closeAllInlineEditors();
    });

    document.addEventListener('focusin', function(e) {
        const target = e.target;
        const openForm = document.querySelector('#available-questions-table .inline-meta-form[style*="display: inline-flex"], #available-questions-table .inline-chapter-form[style*="display: inline-flex"]');
        if (!openForm || openForm.contains(target)) return;
        closeAllInlineEditors();
    });

    // Escape closes the currently open Available Questions inline editor.
    document.addEventListener('keydown', function(e) {
        if (e.key !== 'Escape') return;
        const input = e.target;
        if (!input || (!input.classList.contains('inline-meta-input') && !input.classList.contains('inline-chapter-input'))) return;
        closeAllInlineEditors();
    });

    // Remember the question being edited so the page can return to the same row
    // after the PHP form submission/save.
    document.addEventListener('submit', function(e) {
        const form = e.target;
        if (!form || !form.closest('#available-questions-table')) return;

        const submitter = e.submitter;
        if (!submitter) return;

        if (submitter.name === 'save_bank_meta' || submitter.name === 'save_bank_chapter') {
            sessionStorage.setItem('availableQuestionFocusId', submitter.value || '');
        }
    });
})();

// --- XLSX VALUE AUTOCOMPLETE FOR INLINE QUESTION-DETAIL FIELDS ---
// Uses the current loaded XLSX bank for Chapter, Category, Marks and Difficulty.
// The complete list is shown on focus/click and is narrowed as the user types.
(function initInlineQuestionMetaAutocomplete() {
    const rows = Array.isArray(newQuestionAutocompleteRows) ? newQuestionAutocompleteRows : [];

    function normalise(value) {
        return String(value ?? '').trim().toLocaleLowerCase();
    }

    function uniqueValues(key) {
        const seen = new Set();
        const values = [];
        rows.forEach(row => {
            const value = String(row[key] ?? '').trim();
            if (!value) return;
            const compare = normalise(value);
            if (!seen.has(compare)) {
                seen.add(compare);
                values.push(value);
            }
        });
        return values;
    }

    function closeAll(except) {
        document.querySelectorAll('.qb-inline-autocomplete-list').forEach(list => {
            if (list !== except) list.style.display = 'none';
        });
    }

    function renderSuggestions(input, key, forceOpen) {
        const list = input.parentElement.querySelector('.qb-inline-autocomplete-list');
        if (!list) return;
        const query = normalise(input.value);
        const values = uniqueValues(key);
        const filtered = values.filter(value => normalise(value).includes(query));
        list.innerHTML = '';

        if (!filtered.length) {
            list.style.display = 'none';
            return;
        }

        filtered.slice(0, 50).forEach(value => {
            const item = document.createElement('div');
            item.className = 'qb-autocomplete-item';
            item.textContent = value;
            item.dataset.value = value;
            item.addEventListener('mousedown', function(e) {
                e.preventDefault();
                input.value = value;
                input.dispatchEvent(new Event('input', { bubbles: true }));
                list.style.display = 'none';
            });
            list.appendChild(item);
        });
        list.style.display = 'block';
    }

    function initField(input) {
        if (!input || input.dataset.qbInlineAutocomplete === '1') return;
        const key = input.getAttribute('data-qb-inline-key');
        if (!key) return;
        input.dataset.qbInlineAutocomplete = '1';
        input.setAttribute('autocomplete', 'off');

        const parent = input.parentElement;
        const list = document.createElement('div');
        list.className = 'qb-inline-autocomplete-list qb-autocomplete-list';
        list.setAttribute('role', 'listbox');
        parent.style.position = parent.style.position || 'relative';
        parent.appendChild(list);

        input.addEventListener('focus', function() {
            closeAll(list);
            renderSuggestions(input, key, true);
        });
        input.addEventListener('input', function() {
            closeAll(list);
            renderSuggestions(input, key, true);
        });
        input.addEventListener('keydown', function(e) {
            if (list.style.display === 'none') return;
            const items = Array.from(list.querySelectorAll('.qb-autocomplete-item'));
            if (!items.length) {
                if (e.key === 'Escape') list.style.display = 'none';
                return;
            }
            let activeIndex = items.findIndex(item => item.classList.contains('active'));
            if (e.key === 'ArrowDown') {
                e.preventDefault();
                activeIndex = (activeIndex + 1) % items.length;
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                activeIndex = activeIndex <= 0 ? items.length - 1 : activeIndex - 1;
            } else if (e.key === 'Enter' && activeIndex >= 0) {
                e.preventDefault();
                input.value = items[activeIndex].dataset.value || items[activeIndex].textContent;
                input.dispatchEvent(new Event('input', { bubbles: true }));
                list.style.display = 'none';
                return;
            } else if (e.key === 'Escape') {
                list.style.display = 'none';
                return;
            } else {
                return;
            }
            items.forEach(item => item.classList.remove('active'));
            if (activeIndex >= 0) {
                items[activeIndex].classList.add('active');
                items[activeIndex].scrollIntoView({ block: 'nearest' });
            }
        });
        input.addEventListener('blur', function() {
            setTimeout(() => { list.style.display = 'none'; }, 150);
        });
    }

    function init() {
        document.querySelectorAll('.inline-chapter-input[data-qb-inline-key], .inline-meta-input[data-qb-inline-key]').forEach(initField);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init, { once: true });
    } else {
        init();
    }
})();

// --- XLSX VALUE AUTOCOMPLETE FOR QUESTION EDIT FIELDS ---
// Applies to edit controls in both Available Questions and Selected Questions.
// Category always uses the complete Category list from the loaded XLSX bank;
// it is never filtered by Chapter or Marks.
(function initQuestionEditXlsxAutocomplete() {
    const fieldConfig = [
        { selector: 'input[name="edited_bank_difficulty"], input[name="edited_difficulty"]', key: 'Difficulty' },
        { selector: 'input[name="edited_bank_category"], input[name="edited_category"]', key: 'Category' },
        { selector: 'input[name="edited_bank_marks"], input[name="edited_marks"]', key: 'Marks' }
    ];
    const rows = Array.isArray(newQuestionAutocompleteRows) ? newQuestionAutocompleteRows : [];

    function normalise(value) {
        return String(value ?? '').trim().toLocaleLowerCase();
    }

    function uniqueValues(key) {
        const seen = new Set();
        const values = [];
        rows.forEach(row => {
            const value = String(row[key] ?? '').trim();
            if (!value) return;
            const compare = normalise(value);
            if (!seen.has(compare)) {
                seen.add(compare);
                values.push(value);
            }
        });
        return values;
    }

    function closeAll(except) {
        document.querySelectorAll('.qb-autocomplete-list').forEach(list => {
            if (list !== except) list.style.display = 'none';
        });
    }

    function chooseItem(input, value) {
        input.value = value;
        input.dispatchEvent(new Event('input', { bubbles: true }));
        input.dispatchEvent(new Event('change', { bubbles: true }));
        const list = input.parentElement.querySelector('.qb-autocomplete-list');
        if (list) list.style.display = 'none';
    }

    function renderSuggestions(input, key, forceOpen) {
        const list = input.parentElement.querySelector('.qb-autocomplete-list');
        if (!list) return;
        const query = normalise(input.value);
        const allValues = uniqueValues(key);
        const filtered = allValues.filter(value => normalise(value).includes(query));
        list.innerHTML = '';

        if (!filtered.length) {
            list.style.display = 'none';
            return;
        }

        filtered.slice(0, 50).forEach(value => {
            const item = document.createElement('div');
            item.className = 'qb-autocomplete-item';
            item.textContent = value;
            item.dataset.value = value;
            item.addEventListener('mousedown', function(e) {
                e.preventDefault();
                chooseItem(input, value);
            });
            list.appendChild(item);
        });
        list.style.display = 'block';
    }

    function initField(input, key) {
        if (!input || input.dataset.qbAutocomplete === '1') return;
        input.dataset.qbAutocomplete = '1';
        input.setAttribute('autocomplete', 'off');

        const wrap = document.createElement('div');
        wrap.className = 'qb-autocomplete-wrap';
        input.parentNode.insertBefore(wrap, input);
        wrap.appendChild(input);

        const list = document.createElement('div');
        list.className = 'qb-autocomplete-list';
        list.setAttribute('role', 'listbox');
        wrap.appendChild(list);

        input.addEventListener('focus', function() {
            closeAll(list);
            renderSuggestions(input, key, true);
        });
        input.addEventListener('input', function() {
            closeAll(list);
            renderSuggestions(input, key, true);
        });
        input.addEventListener('keydown', function(e) {
            if (list.style.display === 'none') return;
            const items = Array.from(list.querySelectorAll('.qb-autocomplete-item'));
            if (!items.length) {
                if (e.key === 'Escape') list.style.display = 'none';
                return;
            }
            let activeIndex = items.findIndex(item => item.classList.contains('active'));
            if (e.key === 'ArrowDown') {
                e.preventDefault();
                activeIndex = (activeIndex + 1) % items.length;
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                activeIndex = activeIndex <= 0 ? items.length - 1 : activeIndex - 1;
            } else if (e.key === 'Enter' && activeIndex >= 0) {
                e.preventDefault();
                chooseItem(input, items[activeIndex].dataset.value || items[activeIndex].textContent);
                return;
            } else if (e.key === 'Escape') {
                list.style.display = 'none';
                return;
            } else {
                return;
            }
            items.forEach(item => item.classList.remove('active'));
            if (activeIndex >= 0) {
                items[activeIndex].classList.add('active');
                items[activeIndex].scrollIntoView({ block: 'nearest' });
            }
        });
        input.addEventListener('blur', function() {
            setTimeout(() => { list.style.display = 'none'; }, 120);
        });
    }

    function init() {
        fieldConfig.forEach(config => {
            document.querySelectorAll(config.selector).forEach(input => initField(input, config.key));
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init, { once: true });
    } else {
        init();
    }
})();

function handleAddQuestionSubmit(event, formEl) {
    syncAllCkEditors();

    if (!formEl.checkValidity()) {
        formEl.reportValidity();
        return false;
    }

    const qTextarea = formEl.querySelector('textarea[name="new_question"]');
    if (qTextarea && isHtmlContentEmpty(qTextarea.value)) {
        event.preventDefault();
        alert('Please enter the Question Text.');
        focusCkEditorForTextarea(qTextarea);
        return false;
    }

    // If this is the first question of a newly created Question Bank, ask for the XLSX filename
    const hiddenName = document.getElementById('hiddenNewBankFilename');
    if (isCreatingNewBank && (!hiddenName || hiddenName.value.trim() === '')) {
        event.preventDefault();
        const modal = document.getElementById('saveNewBankModal');
        const input = document.getElementById('newBankFileNameInput');
        if (modal) {
            modal.style.display = 'flex';
            if (input) {
                setTimeout(() => input.focus(), 50);
            }
        }
        return false;
    }

    return true;
}

function setModalEditorData(textarea, html, attempt = 0) {
    if (!textarea) return;
    textarea.value = html;
    const editor = window.ckEditorsMap && window.ckEditorsMap.get(textarea);
    if (editor) {
        editor.setData(html);
        setTimeout(() => focusCkEditorForTextarea(textarea), 50);
        return;
    }
    if (attempt < 20) {
        setTimeout(() => setModalEditorData(textarea, html, attempt + 1), 60);
    }
}

function openEditQuestionModal(button, mode) {
    if (mode === 'basket' && !canEditBasketQuestions) return;
    const modal = document.getElementById('editQuestionModal');
    if (!modal || !button) return;

    const titleEl = document.getElementById('editQuestionTitle');
    const qno = button.dataset.qno || '';
    if (titleEl) {
        titleEl.textContent = (mode === 'basket' ? 'Edit Basket Question' : 'Edit Question') + (qno ? ' (Q.' + qno + ')' : '');
    }

    const catEl = document.getElementById('modal_edit_category');
    const marksEl = document.getElementById('modal_edit_marks');
    const diffEl = document.getElementById('modal_edit_difficulty');
    const optA = document.getElementById('modal_edit_opt_a');
    const optB = document.getElementById('modal_edit_opt_b');
    const optC = document.getElementById('modal_edit_opt_c');
    const optD = document.getElementById('modal_edit_opt_d');
    const optGrid = document.getElementById('modal_edit_options_grid');
    const saveBtn = document.getElementById('modal_edit_save_btn');
    const textarea = document.getElementById('modal_edit_question');

    const cat = button.dataset.category || '';
    const a = button.dataset.optA || '';
    const b = button.dataset.optB || '';
    const c = button.dataset.optC || '';
    const d = button.dataset.optD || '';

    if (catEl) catEl.value = cat;
    if (marksEl) marksEl.value = button.dataset.marks || '';
    if (diffEl) diffEl.value = button.dataset.difficulty || '';
    if (optA) optA.value = a;
    if (optB) optB.value = b;
    if (optC) optC.value = c;
    if (optD) optD.value = d;

    if (optGrid) {
        const showOpts = (a !== '' || b !== '' || c !== '' || d !== '' || cat.toLowerCase().includes('mcq'));
        optGrid.style.display = showOpts ? 'grid' : 'none';
    }

    if (saveBtn) {
        saveBtn.name = (mode === 'basket') ? 'save_edit' : 'save_bank_edit';
        saveBtn.value = button.dataset.id || '';
    }

    modal.classList.add('open');
    if (typeof initCkEditors === 'function') {
        initCkEditors();
    }
    setModalEditorData(textarea, button.dataset.question || '');
}

function closeEditQuestionModal() {
    const modal = document.getElementById('editQuestionModal');
    if (!modal) return;
    modal.classList.remove('open');
}

function handleEditModalSubmit(event, formEl) {
    syncAllCkEditors();
    const qTextarea = formEl.querySelector('textarea[name="edited_bank_question"]');
    if (qTextarea && isHtmlContentEmpty(qTextarea.value)) {
        event.preventDefault();
        alert('Question text cannot be empty.');
        focusCkEditorForTextarea(qTextarea);
        return false;
    }
    rememberEditScrollPosition();
    const saveBtn = document.getElementById('modal_edit_save_btn');
    if (saveBtn && saveBtn.name === 'save_bank_edit') {
        sessionStorage.setItem('availableQuestionFocusId', saveBtn.value || '');
    }
    if (typeof showLoadingOverlay === 'function') {
        showLoadingOverlay('Saving Question...');
    }
    return true;
}

function handleBankEditSubmit(event, formEl) {
    if (formEl.dataset.cancelling === '1') {
        return true;
    }
    syncAllCkEditors();
    const qTextarea = formEl.querySelector('textarea[name="edited_bank_question"]');
    if (qTextarea && isHtmlContentEmpty(qTextarea.value)) {
        event.preventDefault();
        alert('Question text cannot be empty.');
        focusCkEditorForTextarea(qTextarea);
        return false;
    }
    return true;
}

function confirmSaveNewBankAndSubmit() {
    syncAllCkEditors();
    const input = document.getElementById('newBankFileNameInput');
    let rawName = input ? input.value.trim() : '';

    if (rawName === '') {
        alert('Please enter a filename for the new Question Bank (.xlsx).');
        if (input) input.focus();
        return;
    }

    // Strip any trailing .xlsx before checking duplicates
    let baseName = rawName.replace(/\.xlsx$/i, '');
    let safeBase = baseName.replace(/[^A-Za-z0-9._ -]/g, '_').trim();

    if (safeBase === '') {
        alert('Please enter a valid filename using letters or numbers.');
        if (input) input.focus();
        return;
    }

    if (Array.isArray(existingBanks) && existingBanks.includes(safeBase.toLowerCase())) {
        if (!confirm(`A Question Bank named "${safeBase}.xlsx" already exists in your folder. Do you want to overwrite it?`)) {
            if (input) input.focus();
            return;
        }
    }

    const hiddenName = document.getElementById('hiddenNewBankFilename');
    if (hiddenName) {
        hiddenName.value = safeBase + '.xlsx';
    }

    document.getElementById('saveNewBankModal').style.display = 'none';

    const form = document.getElementById('add-question-form');
    if (form) {
        const trigger = document.createElement('input');
        trigger.type = 'hidden';
        trigger.name = 'add_new_question_to_bank';
        trigger.value = '1';
        form.appendChild(trigger);
        form.submit();
    }
}

// --- COLLAPSIBLE BASKET SECTIONS (Collapsed by Default) ---
function getExpandedSectionsSet() {
    try {
        const raw = sessionStorage.getItem(EXPANDED_SECTIONS_KEY);
        const arr = raw ? JSON.parse(raw) : [];
        return new Set(Array.isArray(arr) ? arr : []);
    } catch (e) {
        return new Set();
    }
}

function saveExpandedSectionsSet(setObj) {
    try {
        sessionStorage.setItem(EXPANDED_SECTIONS_KEY, JSON.stringify(Array.from(setObj)));
    } catch (e) {}
}

function clearExpandedSectionsMemory() {
    try {
        sessionStorage.removeItem(EXPANDED_SECTIONS_KEY);
    } catch (e) {}
}

// Preserve the exact viewport position when an edit form is saved/cancelled.
// This prevents competing smooth-scroll/focus operations from making the page jump.
function rememberEditScrollPosition() {
    try {
        sessionStorage.setItem('qpg_edit_restore_scroll_y', String(window.scrollY || window.pageYOffset || 0));
        sessionStorage.setItem('qpg_edit_restore_scroll_pending', '1');
    } catch (e) {}
}

function consumeEditScrollPosition() {
    try {
        if (sessionStorage.getItem('qpg_edit_restore_scroll_pending') !== '1') return null;
        const raw = sessionStorage.getItem('qpg_edit_restore_scroll_y');
        sessionStorage.removeItem('qpg_edit_restore_scroll_pending');
        sessionStorage.removeItem('qpg_edit_restore_scroll_y');
        const y = Number(raw);
        return Number.isFinite(y) ? y : null;
    } catch (e) {
        return null;
    }
}

window.qpgEditRestoreScrollY = consumeEditScrollPosition();

function setBasketSectionState(hash, expand, persist = true) {
    const rows = document.querySelectorAll('.sec-rows-' + hash);
    const icon = document.getElementById('sec-toggle-icon-' + hash);
    rows.forEach(r => {
        r.style.display = expand ? '' : 'none';
    });
    if (icon) {
        icon.innerText = expand ? '▾' : '▸';
    }
    if (persist) {
        const expandedSet = getExpandedSectionsSet();
        if (expand) {
            expandedSet.add(hash);
        } else {
            expandedSet.delete(hash);
        }
        saveExpandedSectionsSet(expandedSet);
    }
}

function toggleBasketSection(hash) {
    const icon = document.getElementById('sec-toggle-icon-' + hash);
    const isCurrentlyExpanded = icon && icon.innerText.trim() === '▾';
    setBasketSectionState(hash, !isCurrentlyExpanded, true);
}

function toggleAllBasketSections(expand) {
    const tbodies = document.querySelectorAll('.basket-section-tbody');
    tbodies.forEach(tb => {
        const hash = tb.getAttribute('data-section-hash');
        if (hash) {
            setBasketSectionState(hash, expand, true);
        }
    });
}

function applySavedCollapsibleStates() {
    const expandedSet = getExpandedSectionsSet();
    document.querySelectorAll('.basket-section-tbody').forEach(tb => {
        const hash = tb.getAttribute('data-section-hash');
        const forceExpand = tb.getAttribute('data-force-expand') === '1';
        if (!hash) return;
        if (forceExpand) {
            expandedSet.add(hash);
            saveExpandedSectionsSet(expandedSet);
            setBasketSectionState(hash, true, false);
        } else {
            // Default is collapsed unless explicitly expanded earlier in this session
            setBasketSectionState(hash, expandedSet.has(hash), false);
        }
    });
}

// --- INLINE SECTION HEADING & ORDER AUTO-SAVE ---
document.addEventListener('DOMContentLoaded', function () {
    renumberBasketSections();
});
let sectionAutoSaveTimers = {};

function showSectionSavedBadge(hash) {
    const badge = document.getElementById('sec-save-status-' + hash);
    if (!badge) return;
    badge.classList.add('visible');
    clearTimeout(badge._hideTimer);
    badge._hideTimer = setTimeout(() => {
        badge.classList.remove('visible');
    }, 1800);
}

function renumberBasketSections() {
    const tbodies = Array.from(document.querySelectorAll('#basket-section .basket-section-tbody'));
    tbodies.forEach((tbody, index) => {
        const order = index + 1;
        const input = tbody.querySelector('.sec-order-input');
        const letter = tbody.querySelector('.sec-order-badge');
        const up = tbody.querySelector('.sec-sort-btn:first-child');
        const down = tbody.querySelector('.sec-sort-btn:last-child');
        if (input) input.value = order;
        if (letter) letter.textContent = sectionOrderRoman(index);
        if (up) up.disabled = index === 0;
        if (down) down.disabled = index === tbodies.length - 1;
    });
}

function sectionOrderRoman(index) {
    let number = (Number(index) || 0) + 1;
    const map = [
        [1000, 'M'], [900, 'CM'], [500, 'D'], [400, 'CD'],
        [100, 'C'], [90, 'XC'], [50, 'L'], [40, 'XL'],
        [10, 'X'], [9, 'IX'], [5, 'V'], [4, 'IV'], [1, 'I']
    ];
    let roman = '';
    map.forEach(([value, symbol]) => {
        while (number >= value) {
            roman += symbol;
            number -= value;
        }
    });
    return roman;
}

function moveBasketSection(hash, direction) {
    const tbody = document.querySelector('#basket-section .basket-section-tbody[data-section-hash="' + hash + '"]');
    if (!tbody) return;
    const all = Array.from(document.querySelectorAll('#basket-section .basket-section-tbody'));
    const index = all.indexOf(tbody);
    const newIndex = index + Number(direction);
    if (index < 0 || newIndex < 0 || newIndex >= all.length) return;

    if (direction < 0) {
        tbody.parentNode.insertBefore(tbody, all[newIndex]);
    } else {
        tbody.parentNode.insertBefore(tbody, all[newIndex].nextSibling);
    }

    renumberBasketSections();
    autoSaveSectionConfig(hash, true);
}

function autoSaveSectionConfig(hash, reloadLayoutOnOrderChange = false) {
    const formData = new FormData();
    formData.append('csrf', csrfTokenValue);
    formData.append('ajax_save_section_config', '1');

    document.querySelectorAll('.sec-order-input').forEach(inp => {
        formData.append(inp.name, inp.value);
    });
    document.querySelectorAll('.sec-heading-input').forEach(inp => {
        formData.append(inp.name, inp.value);
    });

    fetch(window.location.href, {
        method: 'POST',
        body: formData
    })
    .then(r => r.json())
    .then(data => {
        if (data && data.status === 'ok') {
            showSectionSavedBadge(hash);
            if (reloadLayoutOnOrderChange) {
                refreshBasketAndPreviewOrder();
            }
        }
    })
    .catch(() => {});
}

function refreshBasketAndPreviewOrder() {
    fetch(window.location.href)
        .then(r => r.text())
        .then(html => {
            const parser = new DOMParser();
            const doc = parser.parseFromString(html, 'text/html');

            const newBlueprint = doc.getElementById('basket-blueprint-container');
            const curBlueprint = document.getElementById('basket-blueprint-container');
            if (newBlueprint && curBlueprint) {
                curBlueprint.innerHTML = newBlueprint.innerHTML;
            }

            const newTable = doc.getElementById('selected-questions-table');
            const curTable = document.getElementById('selected-questions-table');
            if (newTable && curTable) {
                curTable.innerHTML = newTable.innerHTML;
                applySavedCollapsibleStates();
            }

            const newPreviewBody = doc.getElementById('doc_preview_questions_body');
            const curPreviewBody = document.getElementById('doc_preview_questions_body');
            if (newPreviewBody && curPreviewBody) {
                curPreviewBody.innerHTML = newPreviewBody.innerHTML;
            }
        })
        .catch(() => {});
}

// Keep browser URL bar in sync if a POST action (like loading a saved QP or creating a new QB) changed the active bank
window.addEventListener('DOMContentLoaded', function() {
    initCkEditors();

    if (basketCount === 0) {
        clearExpandedSectionsMemory();
    } else {
        applySavedCollapsibleStates();
    }

    const url = new URL(window.location.href);
    if (url.searchParams.get('bank') !== activeSelectedBank) {
        if (activeSelectedBank === '') {
            url.searchParams.delete('bank');
        } else {
            url.searchParams.set('bank', activeSelectedBank);
        }
        url.searchParams.delete('category');
        url.searchParams.delete('marks');
        url.searchParams.delete('chapter');
        url.searchParams.delete('difficulty');
        url.searchParams.delete('search');
        url.searchParams.delete('page');
        url.searchParams.delete('keep_basket');
        window.history.replaceState({}, '', url);
    }
});

function confirmDeleteQuestionBank() {
    const selectEl = document.getElementById('bank-select');
    const bankName = selectEl ? selectEl.value : '';
    if (!bankName) {
        alert('Please select a Question Bank first.');
        return false;
    }

    const basketWarning = basketCount > 0
        ? `\n\nWARNING: ${basketCount} question(s) are currently in your basket. Deleting this Question Bank will clear the current Question Paper basket and its unsaved paper settings.`
        : '';

    return confirm(`Are you sure you want to delete the Question Bank "${bankName}"? \n\nThe file will be moved to the trash.${basketWarning}`);
}

function showLoadingOverlay(message) {
    const overlay = document.getElementById('loadingOverlay');
    const msgEl = document.getElementById('loadingMessage');
    if (msgEl && message) msgEl.textContent = message;
    if (overlay) overlay.classList.add('open');
}

function loadingMessageForAction(action) {
    if (action === 'load_paper') return 'Loading Question Paper...';
    if (action === 'switch_bank') return 'Loading Question Bank...';
    if (action === 'create_new_qb') return 'Preparing New Question Bank...';
    return 'Saving Question Paper...';
}

window.addEventListener('pageshow', function () {
    const overlay = document.getElementById('loadingOverlay');
    if (overlay) overlay.classList.remove('open');
});

function handleBankChange(selectEl) {
    const currentBank = selectEl.getAttribute('data-current') || '';
    const newBank = selectEl.value;

    if (basketCount > 0 && newBank !== currentBank) {
        pendingUnsavedAction = 'switch_bank';
        pendingUnsavedTarget = newBank;
        const msgEl = document.getElementById('unsavedBasketMessage');
        if (msgEl) {
            msgEl.innerHTML = `You currently have <b>${basketCount} question(s)</b> in your basket. Loading a new Question Bank will clear the basket. Would you like to save your current Question Paper first?`;
        }
        document.getElementById('btnDiscardAndContinue').innerText = '🗑 Discard & Load QB';
        document.getElementById('btnSaveAndContinue').innerText = '💾 Save & Load QB';
        document.getElementById('unsavedBasketModal').style.display = 'flex';
    } else {
        clearExpandedSectionsMemory();
        showLoadingOverlay('Loading Question Bank...');
        selectEl.form.submit();
    }
}

function submitLoadPaperForm(formEl) {
    if (!formEl) return;
    let hiddenLoad = formEl.querySelector('input[name="load_paper"]');
    if (!hiddenLoad) {
        hiddenLoad = document.createElement('input');
        hiddenLoad.type = 'hidden';
        hiddenLoad.name = 'load_paper';
        hiddenLoad.value = '1';
        formEl.appendChild(hiddenLoad);
    }
    showLoadingOverlay('Loading Question Paper...');
    formEl.submit();
}

function handleSavedPaperChange(selectEl) {
    const currentPaper = selectEl.getAttribute('data-current') || '';
    const paperPath = selectEl.value;
    if (!paperPath || paperPath === currentPaper) {
        return;
    }

    if (basketCount > 0) {
        pendingUnsavedAction = 'load_paper';
        pendingUnsavedTarget = paperPath;
        const msgEl = document.getElementById('unsavedBasketMessage');
        if (msgEl) {
            msgEl.innerHTML = `You currently have <b>${basketCount} question(s)</b> in your basket. Loading a saved Question Paper will replace your current basket and load its linked Question Bank. Would you like to save your current Question Paper first?`;
        }
        document.getElementById('btnDiscardAndContinue').innerText = '🗑 Discard & Load QP';
        document.getElementById('btnSaveAndContinue').innerText = '💾 Save & Load QP';
        document.getElementById('unsavedBasketModal').style.display = 'flex';
        return;
    }

    clearExpandedSectionsMemory();
    submitLoadPaperForm(selectEl.form);
}

function cancelUnsavedAction() {
    if (pendingUnsavedAction === 'switch_bank') {
        const selectEl = document.getElementById('bank-select');
        if (selectEl) {
            selectEl.value = selectEl.getAttribute('data-current') || '';
        }
    } else if (pendingUnsavedAction === 'load_paper') {
        const paperSelectEl = document.getElementById('saved-paper-select');
        if (paperSelectEl) {
            paperSelectEl.value = paperSelectEl.getAttribute('data-current') || '';
        }
    }
    pendingUnsavedAction = null;
    pendingUnsavedTarget = null;
    document.getElementById('unsavedBasketModal').style.display = 'none';
}

function discardAndContinueAction() {
    clearExpandedSectionsMemory();
    document.getElementById('unsavedBasketModal').style.display = 'none';
    if (pendingUnsavedAction === 'switch_bank') {
        showLoadingOverlay('Loading Question Bank...');
        document.getElementById('select-bank-form').submit();
    } else if (pendingUnsavedAction === 'load_paper') {
        submitLoadPaperForm(document.getElementById('load-paper-form'));
    } else if (pendingUnsavedAction === 'create_new_qb') {
        showLoadingOverlay('Preparing New Question Bank...');
        document.getElementById('create-new-qb-form').submit();
    }
}

function submitDirectSave(afterAction = '', afterTarget = '') {
    if (!loadedPaperPath) return false;

    clearExpandedSectionsMemory();
    document.getElementById('hiddenCustomFilename').value = '';
    document.getElementById('hiddenSaveTargetPath').value = loadedPaperPath;
    document.getElementById('hiddenAfterSaveAction').value = afterAction || '';
    document.getElementById('hiddenAfterSaveTarget').value = afterTarget || '';

    const form = document.getElementById('export-form');
    if (!form) return false;

    const submitTrigger = document.createElement('input');
    submitTrigger.type = 'hidden';
    submitTrigger.name = 'save_json';
    submitTrigger.value = '1';
    form.appendChild(submitTrigger);
    showLoadingOverlay(loadingMessageForAction(afterAction));
    form.submit();
    return true;
}

function openSaveModal() {
    pendingUnsavedAction = null;
    pendingUnsavedTarget = null;

    // Only an actually loaded Question Paper may be saved silently.
    // A new/cleared Question Paper must always show the filename dialog.
    if (loadedPaperPath && loadedPaperPath.indexOf('saved_papers/') === 0) {
        submitDirectSave();
        return;
    }

    // A genuinely new Question Paper must get a filename from the user.
    const saveModal = document.getElementById('saveModal');
    const input = document.getElementById('customFileNameInput');
    if (saveModal) {
        saveModal.style.display = 'flex';
        if (input) {
            setTimeout(() => input.focus(), 50);
        }
    }
}

function closeSaveModal() {
    document.getElementById('saveModal').style.display = 'none';
    if (pendingUnsavedAction) {
        cancelUnsavedAction();
    }
}

function saveAndContinueAction() {
    document.getElementById('unsavedBasketModal').style.display = 'none';

    // If the current paper was loaded from a saved file, silently update that
    // exact file and then continue with the pending action. New papers must ask for a name.
    if (loadedPaperPath && loadedPaperPath.indexOf('saved_papers/') === 0) {
        const action = pendingUnsavedAction || '';
        const target = pendingUnsavedTarget || '';
        submitDirectSave(action, target);
        return;
    }

    // A new paper has no save target, so ask for its filename as before.
    const saveModal = document.getElementById('saveModal');
    const input = document.getElementById('customFileNameInput');
    if (saveModal) {
        saveModal.style.display = 'flex';
        if (input) {
            setTimeout(() => input.focus(), 50);
        }
    }
}

function processSave() {
    const input = document.getElementById('customFileNameInput');
    const rawName = input ? input.value.trim() : '';
    const safeName = rawName
        .replace(/\.json$/i, '')
        .replace(/[^A-Za-z0-9._ -]/g, '_')
        .trim();

    // Do not block the first save because of the old date-folder duplicate check.
    // The server now owns the final filename and safely adds _1, _2, etc. if needed.
    if (safeName === '') {
        alert('Please enter a filename for the Question Paper.');
        if (input) input.focus();
        return;
    }

    if (pendingUnsavedAction) {
        clearExpandedSectionsMemory();
    }

    document.getElementById('hiddenCustomFilename').value = safeName;
    document.getElementById('hiddenSaveTargetPath').value = '';
    document.getElementById('hiddenAfterSaveAction').value = pendingUnsavedAction || '';
    document.getElementById('hiddenAfterSaveTarget').value = pendingUnsavedTarget ?? '';
    document.getElementById('saveModal').style.display = 'none';

    const form = document.getElementById('export-form');
    const submitTrigger = document.createElement('input');
    submitTrigger.type = 'hidden';
    submitTrigger.name = 'save_json';
    submitTrigger.value = '1';
    form.appendChild(submitTrigger);
    showLoadingOverlay(loadingMessageForAction(pendingUnsavedAction));
    form.submit();
}

document.addEventListener("DOMContentLoaded", function() {

    // Allow pressing Enter inside the Save New Question Bank modal input
    const newBankInput = document.getElementById('newBankFileNameInput');
    if (newBankInput) {
        newBankInput.addEventListener('keydown', function(e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                confirmSaveNewBankAndSubmit();
            }
        });
    }

    // Allow pressing Enter inside the Save Question Paper modal input
    const customFileInput = document.getElementById('customFileNameInput');
    if (customFileInput) {
        customFileInput.addEventListener('keydown', function(e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                processSave();
            }
        });
    }

    // Administrator: teacher edit popup
    const teacherModal = document.getElementById('teacherEditModal');
    const teacherEditForm = document.getElementById('teacherEditForm');
    const teacherEditClose = document.getElementById('teacherEditClose');
    const teacherEditCancel = document.getElementById('teacherEditCancel');

    function closeTeacherEditModal() {
        if (!teacherModal) return;
        teacherModal.classList.remove('open');
        if (teacherEditForm) teacherEditForm.reset();
    }

    function openTeacherEditModal(button) {
        if (!teacherModal) return;
        document.getElementById('edit_teacher_id').value = button.dataset.id || '';
        document.getElementById('edit_display_name').value = button.dataset.name || '';
        document.getElementById('edit_username').value = button.dataset.username || '';
        document.getElementById('edit_subject').value = button.dataset.subject || '';
        document.getElementById('edit_password').value = '';
        teacherModal.classList.add('open');
        setTimeout(() => document.getElementById('edit_display_name').focus(), 50);
    }

    document.querySelectorAll('.teacher-edit-btn').forEach(btn => {
        btn.addEventListener('click', () => openTeacherEditModal(btn));
    });
    if (teacherEditClose) teacherEditClose.addEventListener('click', closeTeacherEditModal);
    if (teacherEditCancel) teacherEditCancel.addEventListener('click', closeTeacherEditModal);
    if (teacherModal) teacherModal.addEventListener('click', closeTeacherEditModal);
    document.addEventListener('keydown', function(e) {
        if (e.key !== 'Escape') return;
        const unsavedModal = document.getElementById('unsavedBasketModal');
        if (unsavedModal && unsavedModal.style.display === 'flex') return;
        const saveNewBankModal = document.getElementById('saveNewBankModal');
        if (saveNewBankModal && saveNewBankModal.style.display === 'flex') return;
        if (teacherModal && teacherModal.classList.contains('open')) {
            closeTeacherEditModal();
            return;
        }
        const adminModal = document.getElementById('adminTeachersModal');
        if (adminModal && adminModal.classList.contains('open')) {
            closeAdminModal();
            return;
        }
        const cpModal = document.getElementById('changePasswordModal');
        if (cpModal && cpModal.classList.contains('open')) {
            closeChangePassword();
            return;
        }
        const sbModal = document.getElementById('selectBankModal');
        if (sbModal && sbModal.classList.contains('open')) {
            closeSelectBankModal();
            return;
        }
        const lpModal = document.getElementById('loadPaperModal');
        if (lpModal && lpModal.classList.contains('open')) {
            closeLoadPaperModal();
            return;
        }
        const cqModal = document.getElementById('createQuestionModal');
        if (cqModal && cqModal.classList.contains('open')) {
            closeCreateQuestionModal();
            return;
        }
        const flModal = document.getElementById('filterModal');
        if (flModal && flModal.classList.contains('open')) {
            closeFilterModal();
            return;
        }
        const icModal = document.getElementById('importCreateBankModal');
        if (icModal && icModal.classList.contains('open')) {
            closeImportBankModal();
            return;
        }
        const suModal = document.getElementById('selectUserModal');
        if (suModal && suModal.classList.contains('open')) {
            closeSelectUserModal();
            return;
        }
        const eqModal = document.getElementById('editQuestionModal');
        if (eqModal && eqModal.classList.contains('open')) {
            closeEditQuestionModal();
            return;
        }
        closeAppMenu();
    });

    const inputSchool = document.getElementById('input_school_name');
    const inputTitle = document.getElementById('input_paper_title');
    const inputClass = document.getElementById('input_class_name');
    const inputSubject = document.getElementById('input_subject_name');
    const previewSchool = document.getElementById('preview_school_name');
    const previewTitle = document.getElementById('preview_paper_title');
    const previewClass = document.getElementById('preview_class_name');
    const previewSubject = document.getElementById('preview_subject_name');
    if (inputSchool && previewSchool) {
        inputSchool.addEventListener('input', e => { previewSchool.innerText = e.target.value.toUpperCase(); });
    }
    if (inputTitle && previewTitle) {
        inputTitle.addEventListener('input', e => { previewTitle.innerText = e.target.value.toUpperCase(); });
    }
    if (inputClass && previewClass) {
        inputClass.addEventListener('input', e => { previewClass.innerText = 'Class: ' + e.target.value.toUpperCase(); });
    }
    if (inputSubject && previewSubject) {
        inputSubject.addEventListener('input', e => { previewSubject.innerText = 'Subject: ' + e.target.value.toUpperCase(); });
    }
    // Keep all Document Preview & Export text configuration fields uppercase when saved.
    const documentConfigInputs = [inputSchool, inputTitle, inputClass, inputSubject].filter(Boolean);
    documentConfigInputs.forEach(function(input) {
        input.addEventListener('input', function() {
            const start = input.selectionStart;
            const end = input.selectionEnd;
            input.value = input.value.toUpperCase();
            try { input.setSelectionRange(start, end); } catch (e) {}
        });
    });

    const exportForm = document.getElementById('export-form');
    if (exportForm) {
        exportForm.addEventListener('submit', function() {
            documentConfigInputs.forEach(function(input) {
                input.value = input.value.toUpperCase();
            });
        });
    }

    // FEATURE 2: UI binding for Dynamic Font Update in Preview
    const inputFont = document.getElementById('input_doc_font');
    if (inputFont) {
        inputFont.addEventListener('change', e => {
            const previewBlock = document.getElementById('doc_preview_block');
            if (previewBlock) previewBlock.style.fontFamily = e.target.value + ', sans-serif';
        });
    }

    // Event delegation for inline Section Heading & Order editing + Auto-Save
    document.addEventListener('input', function(e) {
        if (e.target && e.target.classList.contains('sec-heading-input')) {
            const hash = e.target.getAttribute('data-hash');
            if (!hash) return;

            const previewEl = document.getElementById('preview_heading_' + hash);
            if (previewEl) {
                const letter = previewEl.getAttribute('data-section-roman') || '';
                previewEl.innerText = letter ? (letter + '. ' + e.target.value) : e.target.value;
            }
            const bpTh = document.getElementById('blueprint_th_' + hash);
            if (bpTh) {
                bpTh.title = e.target.value;
            }

            clearTimeout(sectionAutoSaveTimers['heading_' + hash]);
            sectionAutoSaveTimers['heading_' + hash] = setTimeout(() => {
                autoSaveSectionConfig(hash, false);
            }, 350);
        }
    });

    document.addEventListener('change', function(e) {
        if (e.target && e.target.classList.contains('sec-order-input')) {
            const hash = e.target.getAttribute('data-hash');
            if (!hash) return;
            autoSaveSectionConfig(hash, true);
        }

        if (e.target && e.target.id === "select-all-bank") {
            const checkboxes = document.querySelectorAll(".bank-checkbox");
            checkboxes.forEach(cb => cb.checked = e.target.checked);
        }
        if (e.target && e.target.id === "select-all-basket") {
            const checkboxes = document.querySelectorAll(".basket-checkbox, .section-select-all");
            checkboxes.forEach(cb => cb.checked = e.target.checked);
        }
        if (e.target && e.target.classList.contains("section-select-all")) {
            const hash = e.target.getAttribute('data-hash');
            if (hash) {
                document.querySelectorAll('.sec-cb-' + hash).forEach(cb => {
                    cb.checked = e.target.checked;
                });
            }
        }
    });

    // Prevent Enter key inside inline section inputs from accidentally triggering DOCX export
    document.addEventListener('keydown', function(e) {
        if (e.key === 'Enter' && e.target && (e.target.classList.contains('sec-heading-input') || e.target.classList.contains('sec-order-input'))) {
            e.preventDefault();
            e.target.blur();
        }
    });

    let searchTimeout = null;
    let liveSearchSeq = 0;
    const searchInput = document.getElementById('search-input');
    const quickSearchInput = document.getElementById('quick-search-input');
    const quickSearchClear = document.getElementById('quick-search-clear');
    const filterForm = document.getElementById('filter-form');

    function updateQuickSearchClearVisibility(val) {
        if (quickSearchClear) {
            quickSearchClear.style.display = (val && val !== '') ? 'inline-block' : 'none';
        }
    }

    function executeLiveBankSearch(rawValue) {
        if (!filterForm) return;
        const seq = ++liveSearchSeq;
        const url = new URL(window.location.href);
        if (activeBankName !== '') {
            url.searchParams.set('bank', activeBankName);
        }
        const formData = new FormData(filterForm);
        for (const [key, value] of formData.entries()) {
            url.searchParams.set(key, value);
        }
        url.searchParams.set('search', rawValue);
        url.searchParams.set('keep_basket', '1');
        url.searchParams.set('page', '1');

        const table = document.getElementById('available-questions-table');
        if (table) table.style.opacity = '0.5';

        fetch(url.toString())
            .then(response => response.text())
            .then(html => {
                if (seq !== liveSearchSeq) return;
                const parser = new DOMParser();
                const doc = parser.parseFromString(html, 'text/html');

                if (swapAvailableQuestionsDom(doc)) {
                    url.searchParams.delete('keep_basket');
                    window.history.replaceState({}, '', url);
                    if (typeof initCkEditors === 'function') {
                        initCkEditors();
                    }
                }

                if (table) table.style.opacity = '1';
            })
            .catch(() => {
                if (table) table.style.opacity = '1';
            });
    }

    function handleDynamicSearchInput(sourceEl, delayMs = 300) {
        const val = sourceEl.value;
        if (searchInput && sourceEl !== searchInput) searchInput.value = val;
        if (quickSearchInput && sourceEl !== quickSearchInput) quickSearchInput.value = val;
        updateQuickSearchClearVisibility(val);
        clearTimeout(searchTimeout);
        searchTimeout = setTimeout(() => {
            executeLiveBankSearch(val);
        }, delayMs);
    }

    window.clearQuickSearch = function() {
        if (quickSearchInput) quickSearchInput.value = '';
        if (searchInput) searchInput.value = '';
        updateQuickSearchClearVisibility('');
        clearTimeout(searchTimeout);
        executeLiveBankSearch('');
        if (quickSearchInput) quickSearchInput.focus();
    };

    if (searchInput && filterForm) {
        searchInput.addEventListener('input', function() {
            handleDynamicSearchInput(searchInput, 300);
        });
    }

    if (quickSearchInput && filterForm) {
        quickSearchInput.addEventListener('input', function() {
            handleDynamicSearchInput(quickSearchInput, 260);
        });
        quickSearchInput.addEventListener('keydown', function(e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                clearTimeout(searchTimeout);
                executeLiveBankSearch(quickSearchInput.value);
            } else if (e.key === 'Escape' && quickSearchInput.value !== '') {
                e.preventDefault();
                clearQuickSearch();
            }
        });
    }

    const exportBtn = document.querySelector('button[name="export"]');
    if (exportBtn) {
        exportBtn.addEventListener('click', function(e) {
            syncAllCkEditors();
            const eqModalOpen = document.getElementById('editQuestionModal')?.classList.contains('open');
            const hasOpenEdits = eqModalOpen ||
                                 document.querySelector('textarea[name="edited_question"]');

            if (hasOpenEdits) {
                if (!confirm("⚠️ You have an unsaved edit currently open. If you generate the DOCX now, your recent edit will NOT be included. Do you want to proceed without saving?")) {
                    e.preventDefault();
                }
            }
        });
    }
});
</script>

<?php if ($scrollToAvailableQuestions && ! $scrollToCreateQuestion && $editingBasketId === null && ! $scrollToPreview && ! $scrollToBasket && $justEditedBankId === null && $locateBankId === null): ?>
<script>
document.addEventListener("DOMContentLoaded", function() {
    const availableSec = document.getElementById("available-questions-section");
    if (availableSec) {
        availableSec.scrollIntoView({ behavior: "smooth", block: "start" });
        availableSec.focus({ preventScroll: true });
    }
});
</script>
<?php endif; ?>

<?php if ($scrollToCreateQuestion): ?>
<script>
document.addEventListener("DOMContentLoaded", function() {
    openCreateQuestionModal();
});
</script>
<?php endif; ?>

<?php if ($editingBasketId !== null): ?>
<script>
document.addEventListener("DOMContentLoaded", function() {
    const targetRow = document.getElementById("basket-row-<?php echo h($editingBasketId) ?>");
    const textarea = document.getElementById("basket-edit-question-<?php echo h($editingBasketId) ?>");

    if (targetRow) {
        const tbody = targetRow.closest('.basket-section-tbody');
        if (tbody && tbody.dataset.sectionHash) {
            setBasketSectionState(tbody.dataset.sectionHash, true, true);
        }
        targetRow.classList.add("highlight-row");
        targetRow.scrollIntoView({ behavior: "auto", block: "center" });
    }

    if (textarea) {
        setTimeout(() => focusCkEditorForTextarea(textarea), 100);
    }
});
</script>
<?php endif; ?>

<?php if ($scrollToPreview): ?>
<script>
document.addEventListener("DOMContentLoaded", function() {
    const previewSection = document.getElementById("preview-section");
    const previewContainer = document.getElementById("doc-preview-container");
    if (previewSection) {
        previewSection.scrollIntoView({ behavior: "smooth", block: "start" });
    }
    // Keep keyboard focus on the QP preview itself after loading a saved QP.
    if (previewContainer) {
        setTimeout(function() {
            previewContainer.focus({ preventScroll: true });
        }, 120);
    }
});
</script>
<?php endif; ?>

<?php if ($justAddedId !== null && ! $scrollToPreview): ?>
<script>
document.addEventListener("DOMContentLoaded", function() {
    const targetRow = document.getElementById("basket-row-<?php echo h($justAddedId) ?>");
    if (targetRow && targetRow.style.display !== 'none') {
        targetRow.scrollIntoView({ behavior: "smooth", block: "center" });
        targetRow.classList.add("highlight-row");
    }
});
</script>
<?php endif; ?>

<?php if ($focusBasketId !== null && ! $scrollToPreview): ?>
<script>
document.addEventListener("DOMContentLoaded", function() {
    if (window.qpgEditRestoreScrollY !== null) return;
    const targetRow = document.getElementById("basket-row-<?php echo h($focusBasketId) ?>");
    if (!targetRow) return;
    targetRow.scrollIntoView({ behavior: "smooth", block: "center" });
    targetRow.classList.add("highlight-row");
    const editButton = targetRow.querySelector('button[name="edit_id"]');
    if (editButton) {
        setTimeout(() => editButton.focus({ preventScroll: true }), 250);
    }
});
</script>
<?php endif; ?>

<?php if ($locateBankId !== null): ?>
<script>
document.addEventListener("DOMContentLoaded", function() {
    highlightAndScrollToBankRow(<?php echo (int) $locateBankId; ?>);
});
</script>
<?php endif; ?>

<?php if ($justEditedBankId !== null): ?>
<script>
(function () {
    if (window.qpgEditRestoreScrollY !== null) return;
    const targetId = <?php echo json_encode((string) $justEditedBankId); ?>;

    function focusEditedAvailableQuestion() {
        const row = document.getElementById('bank-row-' + targetId);
        if (!row) return false;

        row.classList.add('highlight-row');

        // Keep the same question in view without allowing the later focus
        // operation to move the page somewhere else.
        row.scrollIntoView({ behavior: 'auto', block: 'center' });

        const textarea = row.querySelector('textarea.ck-question-editor');

        // CKEditor 5 replaces the textarea with its editing UI. Focus the
        // actual contenteditable element, not the hidden textarea.
        if (textarea) {
            const editor = window.ckEditorsMap && window.ckEditorsMap.get(textarea);

            if (editor && editor.editing && editor.editing.view) {
                editor.editing.view.focus();

                // Put the caret at the end of the existing question.
                try {
                    const model = editor.model;
                    model.change(writer => {
                        const root = model.document.getRoot();
                        writer.setSelection(writer.createPositionAt(root, 'end'));
                    });
                } catch (e) {}

                return true;
            }

            const editable = row.querySelector('.ck-editor__editable[contenteditable="true"]');
            if (editable) {
                editable.focus();
                return true;
            }
        }

        return false;
    }

    function startFocusPolling() {
        let attempts = 0;
        const maxAttempts = 100;

        const timer = setInterval(function () {
            attempts++;

            if (focusEditedAvailableQuestion() || attempts >= maxAttempts) {
                clearInterval(timer);
            }
        }, 50);

        // Also try immediately.
        focusEditedAvailableQuestion();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', startFocusPolling, { once: true });
    } else {
        startFocusPolling();
    }
})();
</script>
<?php endif; ?>

<script>
// Restore the viewport after Save/Cancel without smooth scrolling or focus jumps.
(function () {
    const restoreY = window.qpgEditRestoreScrollY;
    if (restoreY === null || restoreY === undefined) return;

    function restoreViewport() {
        window.scrollTo({ top: restoreY, left: 0, behavior: 'auto' });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', restoreViewport, { once: true });
    } else {
        restoreViewport();
    }

    // CKEditor initialization can change layout after DOMContentLoaded; restore again.
    setTimeout(restoreViewport, 50);
    setTimeout(restoreViewport, 200);
})();
</script>

<?php if ($scrollToBasket && $editingBasketId === null && ! $scrollToPreview): ?>
<script>
document.addEventListener("DOMContentLoaded", function() {
    if (window.qpgEditRestoreScrollY !== null) return;
    const basketSec = document.getElementById("basket-section");
    if (basketSec) {
        basketSec.scrollIntoView({ behavior: "smooth", block: "start" });
    }
});
</script>
<?php endif; ?>

</body>
</html>