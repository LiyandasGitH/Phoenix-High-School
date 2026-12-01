<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/facebook-reviews.php';

header('Content-Type: application/json; charset=UTF-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: public, max-age=60, stale-while-revalidate=300');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    echo json_encode(['error' => 'This endpoint only accepts GET requests.']);
    exit;
}

try {
    $db = facebook_reviews_db();
    $reviews = $db->query(
        'SELECT id, reviewer_name, review_text, recommendation, review_date, source_url
         FROM facebook_reviews
         WHERE published = 1
         ORDER BY review_date DESC, id DESC
         LIMIT 100'
    )->fetchAll();

    echo json_encode([
        'pageUrl' => FACEBOOK_PAGE_URL,
        'reviews' => $reviews,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $exception) {
    error_log('Phoenix Facebook reviews API error: ' . $exception->getMessage());
    http_response_code(503);
    echo json_encode(['error' => 'Reviews are temporarily unavailable.']);
}
