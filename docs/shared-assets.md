# Shared assets across dev and production

Dev and production share the database and the same S3 bucket. S3 is the durable
store for `backgrounds/`, `backgrounds-full/` and `thumbnails/`. Local folders
under `assets/` are caches and are never synchronized by code deployment.
Character art stays local and comes from the repository.

## Reads

`comicAssetFile()` fetches missing generated assets from S3, validates image
bytes/dimensions/size and atomically installs a local cache file. The image
proxy and thumbnail regeneration use this helper. Downloads use the configured
bucket and AWS SDK, not a user-provided storage host; they are bounded to 12 MiB
and use connection/request timeouts. The S3 credentials must permit `GetObject`
as well as `PutObject` on the three asset prefixes on both servers. Matt manages
AWS permissions and any source-IP restrictions.

Backgrounds use unique random filenames and existing local copies are reused.
Thumbnail keys can be overwritten, so server-side thumbnail reads always refresh
from S3. Newly uploaded thumbnails carry `Cache-Control: no-cache`, allowing
browsers to store them but requiring revalidation before reuse. Backgrounds
carry a long immutable cache policy. Public pages continue to use S3 URLs.
Previously cached responses with older cache headers can remain until their old
freshness lifetime expires; these headers cannot retroactively invalidate them.

Reads fail explicitly if a required object is missing or cannot be validated;
the application does not silently substitute an old thumbnail after a failed
refresh. Local cache files are replaced by atomic rename so readers cannot see
partially downloaded or uploaded content. Existing shared directory symlinks
are compatible; individual cache-file symlinks are rejected.

## Saves and thumbnails

Originals, cropped panels and the thumbnail must all upload successfully before
the comic's database transaction commits. SDK failures produce a generic save
error and roll back the database record. SDK errors and signed requests are not
printed or logged. Local files are published only after their upload succeeds.
Thumbnail regeneration also reports upload failure rather than claiming success.

S3 uploads and database transactions are not one atomic operation. If a later
step fails after an upload, unreferenced objects/cached images can remain. They
are not automatically deleted, and a separate audited cleanup can be designed
later. A failed regeneration can leave an uploaded thumbnail on S3 if subsequent
local cache publication fails; retrying the operation repairs the local cache.

## Rollout

1. Deploy this code to dev and verify a missing local asset can be fetched from
   S3. Do not remove existing files to test; use an existing S3 asset absent from
   that cache, or an isolated temporary cache directory.
2. Manually deploy the same asset-reading code to production. Preserve each
   environment's config, dependencies, authentication and cached uploads.
3. Verify both use the same database, bucket and prefixes. Inventory existing
   assets to identify any files that never reached S3; those need a deliberate
   backfill by Matt before local copies are treated as disposable.
4. Matt tests generation in dev and public display in production, then thumbnail
   regeneration across instances. No agent test should generate public comics
   without authorization.

Until production receives this code, public S3 images can still display but
production's server-side operations retain their old local-file requirements.
No cache directories or old-server assets are deleted by this change.

## Local verification

```sh
php tests/asset-storage.test.php
php tests/shared-save.test.php
php tests/write-image-security.test.php
```

The first uses isolated caches and injected downloads/uploads. The save tests
use a disposable SQLite database, generated fixture images, and a fake S3 client
to test successful publication and rollback at each of the seven upload steps.
They do not access the live database, S3 credentials or `key.php`.
