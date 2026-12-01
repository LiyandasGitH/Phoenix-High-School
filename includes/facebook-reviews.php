<?php
declare(strict_types=1);

const FACEBOOK_PAGE_ID = '100057652381114';
const FACEBOOK_PAGE_URL = 'https://www.facebook.com/profile.php?id=100057652381114';

function facebook_reviews_db(): PDO
{
    $path = trim((string)(getenv('PHOENIX_REVIEWS_DB_PATH') ?: ''));
    if ($path === '') {
        throw new RuntimeException('Review storage is not configured.');
    }

    $directory = dirname($path);
    if (!is_dir($directory) || !is_writable($directory)) {
        throw new RuntimeException('Review storage is not available.');
    }

    $db = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $db->exec('PRAGMA busy_timeout = 5000');
    $db->exec('PRAGMA journal_mode = WAL');
    $db->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS facebook_reviews (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            external_key TEXT UNIQUE,
            reviewer_name TEXT NOT NULL,
            review_text TEXT NOT NULL DEFAULT '',
            recommendation TEXT NOT NULL CHECK (recommendation IN ('positive', 'negative')),
            review_date TEXT NOT NULL,
            source_url TEXT NOT NULL DEFAULT '',
            source_method TEXT NOT NULL DEFAULT 'manual',
            published INTEGER NOT NULL DEFAULT 0 CHECK (published IN (0, 1)),
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )
    SQL
    );
    $db->exec("CREATE TABLE IF NOT EXISTS facebook_reviews_meta (meta_key TEXT PRIMARY KEY, meta_value TEXT NOT NULL)");

    return $db;
}

function facebook_review_source_url(string $value): string
{
    $value = trim($value);
    if ($value === '') {
        return FACEBOOK_PAGE_URL;
    }

    $parts = parse_url($value);
    $host = strtolower((string)($parts['host'] ?? ''));
    if (($parts['scheme'] ?? '') !== 'https' || ($host !== 'facebook.com' && !str_ends_with($host, '.facebook.com'))) {
        throw new InvalidArgumentException('Use a secure Facebook URL for the original review.');
    }

    return $value;
}

function facebook_review_date(string $value): string
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    $errors = DateTimeImmutable::getLastErrors();
    if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
        throw new InvalidArgumentException('Enter a valid review date.');
    }

    return $date->format('Y-m-d');
}

function facebook_review_length(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
}

function facebook_store_review(PDO $db, array $review): bool
{
    $statement = $db->prepare(
        'INSERT OR IGNORE INTO facebook_reviews
            (external_key, reviewer_name, review_text, recommendation, review_date, source_url, source_method, published)
         VALUES
            (:external_key, :reviewer_name, :review_text, :recommendation, :review_date, :source_url, :source_method, :published)'
    );
    $statement->execute([
        ':external_key' => $review['external_key'] ?? null,
        ':reviewer_name' => $review['reviewer_name'],
        ':review_text' => $review['review_text'],
        ':recommendation' => $review['recommendation'],
        ':review_date' => $review['review_date'],
        ':source_url' => $review['source_url'],
        ':source_method' => $review['source_method'] ?? 'manual',
        ':published' => (int)($review['published'] ?? 0),
    ]);

    return $statement->rowCount() === 1;
}
