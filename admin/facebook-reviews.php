<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/facebook-reviews.php';

ini_set('display_errors', '0');
ini_set('log_errors', '1');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store, max-age=0');
header("Content-Security-Policy: default-src 'self'; style-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'self'");

$isHttps = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== '' && $_SERVER['HTTPS'] !== 'off';
session_name('phoenix_reviews_admin');
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => $isHttps,
    'httponly' => true,
    'samesite' => 'Strict',
]);
session_start();

if (($_SESSION['reviews_admin_authenticated'] ?? false) === true) {
    $lastActivity = (int)($_SESSION['reviews_admin_last_activity'] ?? 0);
    if ($lastActivity < time() - 1800) {
        unset($_SESSION['reviews_admin_authenticated'], $_SESSION['reviews_admin_last_activity']);
        $_SESSION['reviews_flash'] = 'Your session expired. Sign in again to continue.';
    } else {
        $_SESSION['reviews_admin_last_activity'] = time();
    }
}

$adminUsername = trim((string)(getenv('PHOENIX_REVIEWS_ADMIN_USERNAME') ?: ''));
$adminPasswordHash = (string)(getenv('PHOENIX_REVIEWS_ADMIN_PASSWORD_HASH') ?: '');
$adminConfigured = $adminUsername !== '' && $adminPasswordHash !== '';
$csrf = (string)($_SESSION['reviews_csrf'] ?? '');
if ($csrf === '') {
    $csrf = bin2hex(random_bytes(32));
    $_SESSION['reviews_csrf'] = $csrf;
}

function reviews_admin_h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function reviews_admin_redirect(): void
{
    header('Location: ' . strtok((string)($_SERVER['REQUEST_URI'] ?? '/admin/facebook-reviews.php'), '?'), true, 303);
    exit;
}

function facebook_graph_get(array $parameters): array
{
    $token = trim((string)(getenv('META_PAGE_ACCESS_TOKEN') ?: ''));
    if ($token === '') {
        throw new RuntimeException('Facebook API import is not configured on this server.');
    }

    $parameters['access_token'] = $token;
    $url = 'https://graph.facebook.com/v21.0/' . FACEBOOK_PAGE_ID . '/ratings?' . http_build_query($parameters);
    if (function_exists('curl_init')) {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ]);
        $body = curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);
        curl_close($curl);
        if ($body === false || $status < 200 || $status >= 300) {
            throw new RuntimeException($error !== '' ? 'Facebook could not be reached.' : 'Facebook rejected the review import. Check the Page token and permissions.');
        }
    } else {
        $context = stream_context_create(['http' => [
            'method' => 'GET',
            'timeout' => 12,
            'ignore_errors' => true,
            'header' => "Accept: application/json\r\n",
        ], 'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
        ]]);
        $body = @file_get_contents($url, false, $context);
        $statusLine = $http_response_header[0] ?? '';
        if ($body === false || !preg_match('/\s2\d\d\s/', $statusLine)) {
            throw new RuntimeException('Facebook could not return reviews. Check server network access, the Page token, and permissions.');
        }
    }

    $result = json_decode((string)$body, true);
    if (!is_array($result) || isset($result['error'])) {
        throw new RuntimeException('Facebook returned an invalid response or an API error.');
    }

    return $result;
}

function import_facebook_reviews(PDO $db): array
{
    $cursor = $db->query("SELECT meta_value FROM facebook_reviews_meta WHERE meta_key = 'import_cursor'")->fetchColumn();
    $cursor = is_string($cursor) && $cursor !== '' ? $cursor : null;
    $added = 0;
    $skipped = 0;
    $parameters = [
        'fields' => 'created_time,has_review,review_text,recommendation_type,reviewer{name}',
        'limit' => '100',
    ];
    if ($cursor !== null) {
        $parameters['after'] = $cursor;
    }
    $result = facebook_graph_get($parameters);
    foreach (($result['data'] ?? []) as $item) {
        if (!is_array($item) || !isset($item['created_time'])) {
            $skipped++;
            continue;
        }
        $type = strtolower((string)($item['recommendation_type'] ?? ''));
        if (!in_array($type, ['positive', 'negative'], true)) {
            $skipped++;
            continue;
        }
        try {
            $reviewDate = (new DateTimeImmutable((string)$item['created_time']))->format('Y-m-d');
        } catch (Throwable $exception) {
            $skipped++;
            continue;
        }

        $reviewer = trim((string)($item['reviewer']['name'] ?? ''));
        $reviewText = trim((string)($item['review_text'] ?? ''));
        $externalKey = hash('sha256', implode("\0", [$reviewer, $reviewDate, $type, $reviewText]));
        $inserted = facebook_store_review($db, [
            'external_key' => $externalKey,
            'reviewer_name' => $reviewer !== '' ? $reviewer : 'Facebook reviewer',
            'review_text' => $reviewText,
            'recommendation' => $type,
            'review_date' => $reviewDate,
            'source_url' => FACEBOOK_PAGE_URL,
            'source_method' => 'facebook-api',
            'published' => 0,
        ]);
        $inserted ? $added++ : $skipped++;
    }

    $nextCursor = (string)($result['paging']['cursors']['after'] ?? '');
    $saveCursor = $db->prepare('INSERT INTO facebook_reviews_meta (meta_key, meta_value) VALUES (\'import_cursor\', :cursor) ON CONFLICT(meta_key) DO UPDATE SET meta_value = excluded.meta_value');
    $saveCursor->execute([':cursor' => $nextCursor]);

    return ['added' => $added, 'skipped' => $skipped, 'has_more' => $nextCursor !== ''];
}

$flash = (string)($_SESSION['reviews_flash'] ?? '');
unset($_SESSION['reviews_flash']);
$db = null;
$databaseError = '';
try {
    $db = facebook_reviews_db();
} catch (Throwable $exception) {
    $databaseError = 'Review database is not configured or is unavailable. Ask the site administrator to configure PHOENIX_REVIEWS_DB_PATH.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedCsrf = (string)($_POST['csrf'] ?? '');
    if (!hash_equals($csrf, $postedCsrf)) {
        http_response_code(403);
        $flash = 'Your session expired. Reload this page and try again.';
    } else {
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'login' && $adminConfigured) {
            $tries = (int)($_SESSION['reviews_login_tries'] ?? 0);
            $lastTry = (int)($_SESSION['reviews_login_last_try'] ?? 0);
            if ($lastTry < time() - 600) {
                $tries = 0;
            }
            $username = (string)($_POST['username'] ?? '');
            $password = (string)($_POST['password'] ?? '');
            if ($tries < 8 && hash_equals($adminUsername, $username) && password_verify($password, $adminPasswordHash)) {
                session_regenerate_id(true);
                $_SESSION['reviews_admin_authenticated'] = true;
                $_SESSION['reviews_admin_last_activity'] = time();
                $_SESSION['reviews_login_tries'] = 0;
                $_SESSION['reviews_csrf'] = bin2hex(random_bytes(32));
                $_SESSION['reviews_flash'] = 'Signed in. Add reviews or approve imported recommendations below.';
                reviews_admin_redirect();
            }
            $_SESSION['reviews_login_tries'] = $tries + 1;
            $_SESSION['reviews_login_last_try'] = time();
            $flash = 'The sign-in details were not accepted.';
        } elseif (($_SESSION['reviews_admin_authenticated'] ?? false) === true && $db instanceof PDO) {
            try {
                if ($action === 'logout') {
                    $_SESSION = [];
                    session_destroy();
                    reviews_admin_redirect();
                } elseif ($action === 'save') {
                    $id = (int)($_POST['id'] ?? 0);
                    $reviewer = trim((string)($_POST['reviewer_name'] ?? ''));
                    $text = trim((string)($_POST['review_text'] ?? ''));
                    $recommendation = (string)($_POST['recommendation'] ?? '');
                    $reviewDate = facebook_review_date((string)($_POST['review_date'] ?? ''));
                    $source = facebook_review_source_url((string)($_POST['source_url'] ?? ''));
                    $published = isset($_POST['published']) ? 1 : 0;
                    if ($reviewer === '' || facebook_review_length($reviewer) > 120) {
                        throw new InvalidArgumentException('Enter a reviewer name of no more than 120 characters.');
                    }
                    if (facebook_review_length($text) > 5000) {
                        throw new InvalidArgumentException('Review text must be 5,000 characters or fewer.');
                    }
                    if (!in_array($recommendation, ['positive', 'negative'], true)) {
                        throw new InvalidArgumentException('Select a Facebook recommendation.');
                    }
                    if ($id > 0) {
                        $statement = $db->prepare('UPDATE facebook_reviews SET reviewer_name = :name, review_text = :text, recommendation = :recommendation, review_date = :date, source_url = :source, published = :published, updated_at = CURRENT_TIMESTAMP WHERE id = :id');
                        $statement->execute([':name' => $reviewer, ':text' => $text, ':recommendation' => $recommendation, ':date' => $reviewDate, ':source' => $source, ':published' => $published, ':id' => $id]);
                    } else {
                        facebook_store_review($db, ['reviewer_name' => $reviewer, 'review_text' => $text, 'recommendation' => $recommendation, 'review_date' => $reviewDate, 'source_url' => $source, 'source_method' => 'manual', 'published' => $published]);
                    }
                    $_SESSION['reviews_flash'] = 'Review saved.';
                    reviews_admin_redirect();
                } elseif ($action === 'delete') {
                    $statement = $db->prepare('DELETE FROM facebook_reviews WHERE id = :id');
                    $statement->execute([':id' => (int)($_POST['id'] ?? 0)]);
                    $_SESSION['reviews_flash'] = 'Review deleted.';
                    reviews_admin_redirect();
                } elseif ($action === 'import') {
                    $counts = import_facebook_reviews($db);
                    $_SESSION['reviews_flash'] = $counts['added'] . ' new review(s) imported as drafts; ' . $counts['skipped'] . ' duplicate or unusable record(s) skipped.' . ($counts['has_more'] ? ' Import again to continue with older recommendations.' : ' The current batch has no older recommendations.');
                    reviews_admin_redirect();
                }
            } catch (Throwable $exception) {
                if ($exception instanceof InvalidArgumentException) {
                    $flash = $exception->getMessage();
                } else {
                    $flash = 'The change could not be completed. Check the database, server configuration, and Facebook API permissions.';
                    error_log('Phoenix review admin error: ' . $exception->getMessage());
                }
            }
        }
    }
}

$authenticated = ($_SESSION['reviews_admin_authenticated'] ?? false) === true;
$editing = null;
$reviews = [];
if ($authenticated && $db instanceof PDO) {
    $editId = (int)($_GET['edit'] ?? 0);
    if ($editId > 0) {
        $statement = $db->prepare('SELECT * FROM facebook_reviews WHERE id = :id');
        $statement->execute([':id' => $editId]);
        $editing = $statement->fetch() ?: null;
    }
    $reviews = $db->query('SELECT * FROM facebook_reviews ORDER BY published ASC, review_date DESC, id DESC LIMIT 200')->fetchAll();
}
$today = (new DateTimeImmutable('now'))->format('Y-m-d');
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Facebook reviews | Phoenix Secondary School</title>
    <link rel="stylesheet" href="../css/styles.css">
    <link rel="stylesheet" href="../css/facebook-reviews-admin.css">
</head>
<body>
<main class="reviews-admin">
    <header class="admin-head">
        <p class="badge badge-red">Phoenix Secondary School</p>
        <h1>Facebook recommendations</h1>
        <p>Manage approved Facebook recommendations displayed on the public contact page.</p>
        <a href="../contact.html#facebook-reviews">View the public section</a>
    </header>

    <?php if ($flash !== ''): ?><p class="admin-alert" role="status"><?= reviews_admin_h($flash) ?></p><?php endif; ?>
    <?php if ($databaseError !== ''): ?><p class="admin-alert" role="alert"><?= reviews_admin_h($databaseError) ?></p><?php endif; ?>
    <?php if (!$adminConfigured): ?>
        <p class="admin-alert" role="alert">Admin sign-in is disabled until the server sets PHOENIX_REVIEWS_ADMIN_USERNAME and PHOENIX_REVIEWS_ADMIN_PASSWORD_HASH.</p>
    <?php elseif (!$authenticated): ?>
        <section class="admin-panel" aria-labelledby="login-heading">
            <h2 id="login-heading">Administrator sign-in</h2>
            <form method="post" class="admin-grid">
                <input type="hidden" name="csrf" value="<?= reviews_admin_h($csrf) ?>">
                <input type="hidden" name="action" value="login">
                <label>Username<input name="username" autocomplete="username" required></label>
                <label>Password<input name="password" type="password" autocomplete="current-password" required></label>
                <button class="btn btn-primary wide" type="submit">Sign in</button>
            </form>
        </section>
    <?php elseif ($db instanceof PDO): ?>
        <div class="admin-topline">
            <p class="admin-note">Imported reviews are saved as drafts. Check them and publish each one deliberately.</p>
            <form method="post">
                <input type="hidden" name="csrf" value="<?= reviews_admin_h($csrf) ?>">
                <input type="hidden" name="action" value="logout">
                <button class="btn btn-outline" type="submit">Sign out</button>
            </form>
        </div>
        <section class="admin-panel" aria-labelledby="review-form-heading">
            <h2 id="review-form-heading"><?= $editing ? 'Edit recommendation' : 'Add a recommendation' ?></h2>
            <p class="admin-note">Only add recommendations that are publicly available on the school’s Facebook Page and approved for display.</p>
            <form method="post" class="admin-grid">
                <input type="hidden" name="csrf" value="<?= reviews_admin_h($csrf) ?>">
                <input type="hidden" name="action" value="save">
                <input type="hidden" name="id" value="<?= (int)($editing['id'] ?? 0) ?>">
                <label>Reviewer name<input name="reviewer_name" maxlength="120" required value="<?= reviews_admin_h((string)($editing['reviewer_name'] ?? '')) ?>"></label>
                <label>Recommendation<select name="recommendation" required>
                    <option value="positive" <?= ($editing['recommendation'] ?? '') === 'positive' ? 'selected' : '' ?>>Recommends this school</option>
                    <option value="negative" <?= ($editing['recommendation'] ?? '') === 'negative' ? 'selected' : '' ?>>Does not recommend</option>
                </select></label>
                <label>Review date<input type="date" name="review_date" required value="<?= reviews_admin_h((string)($editing['review_date'] ?? $today)) ?>"></label>
                <label>Facebook source URL<input type="url" name="source_url" placeholder="https://www.facebook.com/..." value="<?= reviews_admin_h((string)($editing['source_url'] ?? FACEBOOK_PAGE_URL)) ?>"></label>
                <label class="wide">Review text<textarea name="review_text" maxlength="5000"><?= reviews_admin_h((string)($editing['review_text'] ?? '')) ?></textarea></label>
                <label class="admin-check wide"><input type="checkbox" name="published" value="1" <?= !empty($editing['published']) ? 'checked' : '' ?>> Publish this recommendation on the website</label>
                <div class="admin-actions wide"><button class="btn btn-primary" type="submit">Save recommendation</button><?php if ($editing): ?><a class="btn btn-outline" href="<?= reviews_admin_h(strtok((string)$_SERVER['REQUEST_URI'], '?')) ?>">Cancel edit</a><?php endif; ?></div>
            </form>
        </section>

        <section class="admin-panel" aria-labelledby="import-heading">
            <div class="admin-topline"><div><h2 id="import-heading">Import from Facebook</h2><p class="admin-note">This temporary importer uses Graph API v21.0; imports are drafts for review before publishing.</p></div>
                <?php if (trim((string)(getenv('META_PAGE_ACCESS_TOKEN') ?: '')) !== ''): ?>
                    <form method="post"><input type="hidden" name="csrf" value="<?= reviews_admin_h($csrf) ?>"><input type="hidden" name="action" value="import"><button class="btn btn-secondary" type="submit">Import recommendations</button></form>
                <?php else: ?><span class="admin-note">API import is not configured. Manual review management remains available.</span><?php endif; ?>
            </div>
            <p class="admin-note">Meta lists v21.0 expiration as 21 January 2027. The Page access token stays on the server and needs <code>pages_read_user_content</code>.</p>
        </section>

        <section class="admin-panel" aria-labelledby="managed-reviews-heading">
            <h2 id="managed-reviews-heading">Managed recommendations (<?= count($reviews) ?>)</h2>
            <?php if (!$reviews): ?><p>No recommendations have been added yet.</p><?php else: ?>
                <div class="admin-review-list">
                <?php foreach ($reviews as $review): ?>
                    <article class="review-admin-card">
                        <div class="admin-topline"><strong><?= reviews_admin_h((string)$review['reviewer_name']) ?></strong><span class="badge <?= $review['published'] ? 'badge-red' : 'badge-gold' ?>"><?= $review['published'] ? 'Published' : 'Draft' ?></span></div>
                        <small><?= reviews_admin_h((string)$review['review_date']) ?> · <?= $review['recommendation'] === 'positive' ? 'Recommends' : 'Does not recommend' ?> · <?= $review['source_method'] === 'facebook-api' ? 'Imported' : 'Manually added' ?></small>
                        <?php if ((string)$review['review_text'] !== ''): ?><p><?= nl2br(reviews_admin_h((string)$review['review_text'])) ?></p><?php endif; ?>
                        <div class="admin-actions"><a class="btn btn-outline" href="?edit=<?= (int)$review['id'] ?>">Edit</a>
                            <form method="post"><input type="hidden" name="csrf" value="<?= reviews_admin_h($csrf) ?>"><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= (int)$review['id'] ?>"><input type="hidden" name="reviewer_name" value="<?= reviews_admin_h((string)$review['reviewer_name']) ?>"><input type="hidden" name="review_text" value="<?= reviews_admin_h((string)$review['review_text']) ?>"><input type="hidden" name="recommendation" value="<?= reviews_admin_h((string)$review['recommendation']) ?>"><input type="hidden" name="review_date" value="<?= reviews_admin_h((string)$review['review_date']) ?>"><input type="hidden" name="source_url" value="<?= reviews_admin_h((string)$review['source_url']) ?>"><?php if (empty($review['published'])): ?><input type="hidden" name="published" value="1"><button class="btn btn-secondary" type="submit">Publish</button><?php else: ?><button class="btn btn-outline" type="submit">Unpublish</button><?php endif; ?></form>
                            <form method="post" data-confirm-delete><input type="hidden" name="csrf" value="<?= reviews_admin_h($csrf) ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$review['id'] ?>"><button class="btn btn-outline" type="submit">Delete</button></form>
                        </div>
                    </article>
                <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</main>
<script src="../js/facebook-reviews-admin.js" defer></script>
</body>
</html>
