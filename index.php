<?php
require_once 'config.php';

// セッションキャッシュを有効化
session_start();
$cache_time = 60; // キャッシュ有効期間（秒）

// ログインチェック
$is_logged_in = false;
$login_message = '';

// ログイン処理
if (isset($_POST['login']) && isset($_POST['password'])) {
    if ($_POST['password'] === $admin_password) {
        // パスワードが正しい場合
        $auth_token = md5($admin_password . time());
        // 30日間有効なCookieを設定
        setcookie('libertybans_auth', $auth_token, time() + (30 * 24 * 60 * 60), '/');
        $_SESSION['libertybans_auth'] = $auth_token;
        $is_logged_in = true;
        $login_message = '<div class="alert success">ログインに成功しました</div>';
    } else {
        $login_message = '<div class="alert error">パスワードが正しくありません</div>';
    }
}

// ログアウト処理
if (isset($_GET['logout'])) {
    setcookie('libertybans_auth', '', time() - 3600, '/');
    unset($_SESSION['libertybans_auth']);
    $is_logged_in = false;
    $login_message = '<div class="alert info">ログアウトしました</div>';
    header('Location: ./');
    exit;
}

// Cookieからのログイン状態確認
if (!$is_logged_in && isset($_COOKIE['libertybans_auth'])) {
    if (isset($_SESSION['libertybans_auth']) && $_SESSION['libertybans_auth'] === $_COOKIE['libertybans_auth']) {
        $is_logged_in = true;
    }
}

// 未ログインの場合はデータ処理をスキップ
if (!$is_logged_in) {
    // ログインが必要な場合、パスワードフォームだけを表示する
    $punishments = [];
    $total_records = 0;
    $total_pages = 0;
    $current_page = 1;
    $offset = 0;
    $filter_type = '';
    $filter_status = '';
    $search_query = '';
} else {
    // ページネーション設定
    $records_per_page = 20;
    $current_page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
    $offset = ($current_page - 1) * $records_per_page;

    // フィルタリング
    $filter_type = isset($_GET['type']) ? $_GET['type'] : '';
    $filter_status = isset($_GET['status']) ? $_GET['status'] : '';
    $search_query = isset($_GET['search']) ? $_GET['search'] : '';

    // キャッシュキーの作成（フィルタとページによって一意のキー）
    $cache_key = md5("punishments_" . $filter_type . "_" . $filter_status . "_" . $search_query . "_" . $current_page);

    // キャッシュから読み込み（存在し、有効期限内であれば）
    $use_cache = true; // キャッシュ使用フラグ
    if (isset($_GET['nocache'])) {
        $use_cache = false; // キャッシュ無効化用パラメータ
    }

    if ($use_cache && isset($_SESSION[$cache_key]) && $_SESSION[$cache_key]['time'] > (time() - $cache_time)) {
        $punishments = $_SESSION[$cache_key]['data'];
        $total_records = $_SESSION[$cache_key]['total'];
        $total_pages = ceil($total_records / $records_per_page);
    } else {
        // クエリの構築
        $where_clauses = [];
        $params = [];
        $time_param = [time()]; // 現在時刻パラメータを最初に配列に入れておく

        // 処罰タイプフィルター
        if (!empty($filter_type) && in_array($filter_type, ['0', '1', '2', '3'])) {
            $where_clauses[] = "\"type\" = ?";
            $params[] = (int)$filter_type;
        }

        // 状態フィルター (アクティブ/期限切れ)
        if ($filter_status === 'active') {
            $where_clauses[] = "(\"end\" = 0 OR \"end\" > ?)";
            $params[] = time();
        } elseif ($filter_status === 'expired') {
            $where_clauses[] = "\"end\" != 0 AND \"end\" <= ?";
            $params[] = time();
        }

        // 検索クエリ - パフォーマンス向上のため一度にJOINして検索
        if (!empty($search_query)) {
            $where_clauses[] = "(\"reason\" LIKE ? OR EXISTS (SELECT 1 FROM \"libertybans_names\" WHERE \"libertybans_names\".\"uuid\" = \"victim_uuid\" AND \"libertybans_names\".\"name\" LIKE ? LIMIT 1))";
            $params[] = "%$search_query%";
            $params[] = "%$search_query%";
        }

        // WHERE句の構築
        $where_sql = '';
        if (!empty($where_clauses)) {
            $where_sql = 'WHERE ' . implode(' AND ', $where_clauses);
        }

        // 合計レコード数の取得 - COUNT(*) を最適化
        $count_query = "SELECT COUNT(1) FROM \"libertybans_simple_history\" $where_sql";
        $stmt = $pdo->prepare($count_query);
        $stmt->execute($params);
        $total_records = $stmt->fetchColumn();
        $total_pages = ceil($total_records / $records_per_page);

        // 必要なカラムだけを指定して取得
        $query = "
            SELECT 
                \"id\", \"type\", \"victim_uuid\", \"victim_address\", \"operator\", \"reason\", \"scope\", \"start\", \"end\",
                CASE 
                    WHEN \"end\" = 0 THEN 1
                    WHEN \"end\" > ? THEN 1
                    ELSE 0
                END AS \"is_active\"
            FROM 
                \"libertybans_simple_history\"
            $where_sql
            ORDER BY 
                \"start\" DESC
            LIMIT 
                $records_per_page OFFSET $offset
        ";
        $stmt = $pdo->prepare($query);
        $stmt->execute(array_merge($time_param, $params));
        $punishments = $stmt->fetchAll();

        // キャッシュに保存
        $_SESSION[$cache_key] = [
            'time' => time(),
            'data' => $punishments,
            'total' => $total_records
        ];
    }
}

// プレイヤー名解決のキャッシュ
$player_name_cache = [];

// 処罰タイプの名前マッピング
$punishment_types = [
    '0' => 'Ban',
    '1' => 'Mute',
    '2' => 'Warn',
    '3' => 'Kick'
];

// UUID名前解決関数 - キャッシュを活用
function resolvePlayerName($pdo, $uuid, &$player_name_cache) {
    if (empty($uuid)) {
        return 'コンソール';
    }
    
    // キャッシュに存在すればそれを使用
    if (isset($player_name_cache[$uuid])) {
        return $player_name_cache[$uuid];
    }
    
    // UUIDからプレイヤー名を取得
    $stmt = $pdo->prepare("SELECT \"name\" FROM \"libertybans_names\" WHERE \"uuid\" = ? ORDER BY \"updated\" DESC LIMIT 1");
    $stmt->execute([$uuid]);
    $result = $stmt->fetch();
    
    $name = $result ? $result['name'] : substr($uuid, 0, 8) . '...';
    
    // キャッシュに保存
    $player_name_cache[$uuid] = $name;
    
    return $name;
}

// 時間フォーマット関数
function formatTimestamp($timestamp) {
    if ($timestamp === 0) {
        return '無期限';
    }
    return date('Y/m/d H:i:s', $timestamp);
}

// 残り時間計算関数
function getRemainingTime($end_timestamp) {
    if ($end_timestamp === 0) {
        return '無期限';
    }
    
    $now = time();
    if ($end_timestamp <= $now) {
        return '期限切れ';
    }
    
    $seconds_remaining = $end_timestamp - $now;
    
    $days = floor($seconds_remaining / 86400);
    $seconds_remaining %= 86400;
    $hours = floor($seconds_remaining / 3600);
    $seconds_remaining %= 3600;
    $minutes = floor($seconds_remaining / 60);
    
    $time_parts = [];
    if ($days > 0) $time_parts[] = $days . '日';
    if ($hours > 0) $time_parts[] = $hours . '時間';
    if ($minutes > 0) $time_parts[] = $minutes . '分';
    
    return empty($time_parts) ? '1分未満' : implode(' ', $time_parts);
}
?>
<!DOCTYPE html>
<html lang="ja">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>処罰履歴ビューワー</title>
    <link rel="stylesheet" href="styles.css">
</head>
<body>
    <div class="container">
        <header>
            <h1>処罰履歴ビューワー</h1>
        </header>
        
        <?php if (!$is_logged_in): ?>
        <!-- ログインフォーム -->
        <div class="login-form">
            <?php if (!empty($login_message)) echo $login_message; ?>
            <form method="post" action="">
                <h2>ログイン</h2>
                <div class="form-group">
                    <label for="password">パスワード:</label>
                    <input type="password" name="password" id="password" required>
                </div>
                <button type="submit" name="login" class="btn">ログイン</button>
            </form>
        </div>
        <?php else: ?>
        
        <nav>
            <ul>
                <li><a href="index.php">ホーム</a></li>
                <li><a href="index.php?nocache=1">キャッシュクリア</a></li>
                <li><a href="index.php?logout=1">ログアウト</a></li>
            </ul>
        </nav>
        
        <main>
            <section>
                <?php if (!empty($login_message)) echo $login_message; ?>
                
                <!-- フィルターフォーム -->
                <form method="get" action="">                    
                    <input type="text" name="search" placeholder="プレイヤー名または理由で検索" value="<?php echo htmlspecialchars($search_query); ?>">
                    <button type="submit" class="btn">検索</button>
                    <a href="index.php" class="btn">リセット</a>
                </form>
                
                <!-- 処罰記録テーブル -->
                <table>
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>プレイヤー</th>
                            <th>タイプ</th>
                            <th>処罰者</th>
                            <th>理由</th>
                            <th>スコープ</th>
                            <th>開始日時</th>
                            <th>終了日時</th>
                            <th>残り時間</th>
                            <th>状態</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($punishments)): ?>
                            <tr>
                                <td colspan="10" style="text-align: center;">処罰記録が見つかりませんでした</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($punishments as $p): ?>
                                <tr>
                                    <td><?php echo $p['id']; ?></td>
                                    <td>
                                        <?php 
                                        $victim_name = resolvePlayerName($pdo, $p['victim_uuid'], $player_name_cache); 
                                        echo htmlspecialchars($victim_name);
                                        
                                        // IP情報がある場合は表示
                                        if (!empty($p['victim_address'])) {
                                            echo '<br><small>(IP: ' . htmlspecialchars($p['victim_address']) . ')</small>';
                                        }
                                        ?>
                                    </td>
                                    <td>
                                        <span class="badge badge-<?php echo strtolower($punishment_types[$p['type']]); ?>">
                                            <?php echo $punishment_types[$p['type']]; ?>
                                        </span>
                                    </td>
                                    <td><?php echo htmlspecialchars(resolvePlayerName($pdo, $p['operator'], $player_name_cache)); ?></td>
                                    <td><?php echo htmlspecialchars($p['reason']); ?></td>
                                    <td><?php echo htmlspecialchars($p['scope']); ?></td>
                                    <td><?php echo formatTimestamp($p['start']); ?></td>
                                    <td><?php echo formatTimestamp($p['end']); ?></td>
                                    <td><?php echo getRemainingTime($p['end']); ?></td>
                                    <td>
                                        <?php if ($p['is_active']): ?>
                                            <span class="badge badge-active">有効</span>
                                        <?php else: ?>
                                            <span class="badge badge-expired">期限切れ</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
                
                <!-- ページネーション -->
                <?php if ($total_pages > 1): ?>
                    <div class="pagination">
                        <?php if ($current_page > 1): ?>
                            <a href="?page=1&type=<?php echo $filter_type; ?>&status=<?php echo $filter_status; ?>&search=<?php echo urlencode($search_query); ?>">最初</a>
                            <a href="?page=<?php echo $current_page - 1; ?>&type=<?php echo $filter_type; ?>&status=<?php echo $filter_status; ?>&search=<?php echo urlencode($search_query); ?>">&laquo; 前へ</a>
                        <?php endif; ?>
                        
                        <?php
                        $start_page = max(1, $current_page - 2);
                        $end_page = min($total_pages, $current_page + 2);
                        
                        for ($i = $start_page; $i <= $end_page; $i++) {
                            if ($i == $current_page) {
                                echo '<span class="active">' . $i . '</span>';
                            } else {
                                echo '<a href="?page=' . $i . '&type=' . $filter_type . '&status=' . $filter_status . '&search=' . urlencode($search_query) . '">' . $i . '</a>';
                            }
                        }
                        ?>
                        
                        <?php if ($current_page < $total_pages): ?>
                            <a href="?page=<?php echo $current_page + 1; ?>&type=<?php echo $filter_type; ?>&status=<?php echo $filter_status; ?>&search=<?php echo urlencode($search_query); ?>">次へ &raquo;</a>
                            <a href="?page=<?php echo $total_pages; ?>&type=<?php echo $filter_type; ?>&status=<?php echo $filter_status; ?>&search=<?php echo urlencode($search_query); ?>">最後</a>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
                
                <!-- 概要 -->
                <div>
                    <p>全 <?php echo $total_records; ?> 件中 
                       <?php echo ($offset + 1) . ' - ' . min($offset + $records_per_page, $total_records); ?> 件目を表示
                       <?php if ($use_cache && isset($_SESSION[$cache_key]) && $_SESSION[$cache_key]['time'] > (time() - $cache_time)): ?>
                            <small>(キャッシュから表示: <?php echo date('H:i:s', $_SESSION[$cache_key]['time']); ?>)</small>
                       <?php endif; ?>
                    </p>
                </div>
            </section>
        </main>
        <?php endif; ?>
        
        <footer>
            <p>Made By Freeサーバー</p>
        </footer>
    </div>
</body>
</html>