# Facebook recommendations

The contact page renders approved recommendations from `api/facebook-reviews.php`. The records live in SQLite and are managed at `/admin/facebook-reviews.php`. Imported items are drafts until a site administrator reviews and publishes them. Manually added items use the same review process.

## Server requirements

- PHP 8.0 or newer with PDO SQLite enabled.
- HTTPS for the public site and admin page.
- A writable SQLite directory outside the public web root.
- For Meta imports, cURL (preferred) or `allow_url_fopen`, plus outbound HTTPS access.

Create the private database directory on the server and make it writable by the PHP process. Configure these environment variables in the hosting control panel; do not put tokens or passwords in repository files:

```text
PHOENIX_REVIEWS_DB_PATH=/absolute/private/path/phoenix-reviews.sqlite
PHOENIX_REVIEWS_ADMIN_USERNAME=school-review-manager
PHOENIX_REVIEWS_ADMIN_PASSWORD_HASH=<password_hash output>
META_PAGE_ACCESS_TOKEN=<Page access token; optional for manual review management>
```

Generate a password hash on a server with PHP CLI:

```sh
php -r 'echo password_hash("replace-with-a-long-unique-password", PASSWORD_DEFAULT), PHP_EOL;'
```

The database directory must already exist and should not be web-accessible. The admin login remains disabled until both admin environment variables are configured. Use a unique password, keep the site on HTTPS, and restrict environment-variable access to trusted site administrators.

## Manual review management

Open `/admin/facebook-reviews.php`, sign in, and add a recommendation from the official Page. Use the reviewer's public name or a less identifying label if appropriate, the exact review text, the recommendation type and date, and a Facebook source URL. The public page only displays published records. Unpublish or delete a record if it should no longer appear.

The API returns only published records and the fields needed by the public cards. It does not expose drafts, database paths, or Meta credentials.

## Optional Meta import

The temporary importer calls:

```http
GET https://graph.facebook.com/v21.0/100057652381114/ratings
```

The Page access token must have the `pages_read_user_content` permission and an eligible Page task. Each import reads up to 100 recommendations; repeat the import action to continue through older records. Imported recommendations are de-duplicated and stored as drafts; they are never published automatically. The imported reviewer name and review text should be checked against the Page before publishing.

Meta's version schedule lists Graph API v21.0 expiration as 21 January 2027. The Recommendation type is deprecated from v22.0 onward. Treat this importer as a short-lived migration aid; manual addition and moderation continue to work after the importer stops working. Review Meta's current documentation before attempting any API-version change:

- [Graph API versions](https://developers.facebook.com/docs/graph-api/changelog/versions/)
- [Recommendation reference](https://developers.facebook.com/docs/graph-api/reference/recommendation/)
- [Page Ratings reference](https://developers.facebook.com/docs/graph-api/reference/page/ratings/)
