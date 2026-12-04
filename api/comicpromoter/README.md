# Comic Promoter API

This directory contains standalone API endpoints for the `comicpromoter` feature.

## Required Key Configuration

Add the following constants to `api/includes/key.php`:

- `BUFFER_API_KEY`
- Legacy fallback: `BUFFER_ACCESS_TOKEN`
- Optional overrides:
  - `BUFFER_TWITTER_PROFILE_ID` (Buffer Channel ID override)
  - `BUFFER_LINKEDIN_PROFILE_ID` (Buffer Channel ID override)
  - `BUFFER_INSTAGRAM_PROFILE_ID` (Buffer Channel ID override)

`GOOGLE_KEY` is also required for post text generation.

## Endpoints

- `generate_post_text.php` - Generates social copy using Gemini 4 Hydrogen with `[URL_HERE]` placeholder.
- `schedule_buffer_posts.php` - Schedules posts to Buffer for X, LinkedIn, and Instagram using Buffer GraphQL API (`https://api.buffer.com`). Image media uses Buffer's ordered `assets: [{ image: { url } }]` input shape required after May 25, 2026.
- `media.php?id=...` - Serves temporary media files generated from base64 data URLs.
