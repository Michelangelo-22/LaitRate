<?php
// Usage (command line only):
//   php make-admin.php USERNAME            make this user an admin
//   php make-admin.php USERNAME --remove   remove admin rights
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$name = $argv[1] ?? '';
if ($name === '') {
    fwrite(STDERR, "Usage: php make-admin.php USERNAME [--remove]\n");
    exit(1);
}
$file = __DIR__ . '/data/beautysmash.sqlite';
if (!is_file($file)) {
    fwrite(STDERR, "Database not found. Open the website once first so it gets created.\n");
    exit(1);
}
$pdo = new PDO('sqlite:' . $file);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$cols = array_column($pdo->query('PRAGMA table_info(users)')->fetchAll(PDO::FETCH_ASSOC), 'name');
if (!in_array('is_admin', $cols, true)) {
    $pdo->exec('ALTER TABLE users ADD COLUMN is_admin INTEGER NOT NULL DEFAULT 0');
}
$flag = in_array('--remove', $argv, true) ? 0 : 1;
$st = $pdo->prepare('UPDATE users SET is_admin = ? WHERE username = ?');
$st->execute([$flag, $name]);
if ($st->rowCount() === 0) {
    fwrite(STDERR, "No user named \"$name\". Create the account on the website first.\n");
    exit(1);
}
echo $flag ? "$name is now an admin.\n" : "$name is no longer an admin.\n";
