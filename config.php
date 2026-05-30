<?php

// LibertyBans データベース設定
$db_host = 'db_host';    // データベースホスト
$db_name = 'db_name';  // データベース名
$db_user = 'db_username';         // データベースユーザー
$db_pass = 'db_password';             // データベースパスワード
$db_type = "mysql";        // データベースタイプ (mysql, mariadb, または postgresql)

// 管理画面パスワード設定
$admin_password = "login_password"; // デフォルトパスワード（必要に応じて変更してください）

// 接続設定
$dsn = "$db_type:host=$db_host;dbname=$db_name;charset=utf8mb4";
$options = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
];

// SQLモードをANSIに設定（MariaDBとMySQLの場合）
$sql_mode_query = "SET @@SQL_MODE = CONCAT(@@SQL_MODE, ',ANSI');";

try {
    // PDO接続を確立
    $pdo = new PDO($dsn, $db_user, $db_pass, $options);
    
    // MySQL/MariaDBの場合、SQLモードを設定
    if ($db_type == "mysql" || $db_type == "mariadb") {
        $pdo->exec($sql_mode_query);
    }
} catch (PDOException $e) {
    // エラーハンドリング
    die("データベース接続エラー: " . $e->getMessage());
}
?>