# Manual production deployment

Production deployment is manual. GitHub Actions deploys only to dev; the
previous production SFTP workflow and helper have been removed.

Before merging the PR removing that workflow, disable the existing **Deploy
production** workflow in GitHub Actions. Its `pull_request_target` merge event
may use the workflow definition from the PR base. Matt also removes the
production environment and its credentials in GitHub settings.

When deploying production code manually, preserve server-local `.htaccess`,
`api/includes/key.php`, `vendor/`, `admin/`, `backup/`, generated image caches
and Comic Promoter temporary files. Do not copy dev configuration or credentials.
Matt installs production Composer dependencies separately when needed.

Both environments must point to the same database and S3 asset bucket/prefixes.
See [shared asset storage](shared-assets.md). Deploy the shared-asset changes
to production before relying on local cache misses there. Existing production
code still requires local files for server-side thumbnail generation and imgproxy.
