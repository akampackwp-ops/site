# Cloudflare integration

This directory contains the shared Cloudflare integration layer for the CMS.

## Components

- `api.php`: a small PHP client for the Cloudflare REST API. It can be reused by modules that need zone, DNS, cache, or other Cloudflare API operations.
- `worker.js`: the existing Telegram gateway Worker extracted from the legacy `s/CloudflareWorker` directory. It handles Telegram webhook registration, account linking, and sending channel messages.
- `wrangler.toml.example`: a deployment template. Replace the placeholder KV namespace ID with the namespace created in your Cloudflare account.

## Secrets and bindings

The Telegram Worker expects these Worker secrets:

- `TELEGRAM_BOT_TOKEN`
- `TELEGRAM_WEBHOOK_SECRET`
- `WEBHOOK_SETUP_KEY`
- `GATEWAY_KEY`

It also expects a KV namespace binding named `TELEGRAM_USERS`.

Do not commit real tokens, account identifiers, private keys, or production KV namespace IDs. Configure secrets with Wrangler or the Cloudflare dashboard.

The PHP client expects the Cloudflare API token to be passed by the caller. The caller must retrieve it from the CMS private secret store; do not store it in this directory or expose it to browser JavaScript. Create a token with only the permissions needed for the requested operation.

## Routes exposed by the Telegram Worker

- `POST /setup-webhook`: registers the Telegram webhook; requires `X-Webhook-Setup-Key`.
- `POST /telegram-webhook`: receives Telegram updates; validates Telegram's secret-token header.
- `POST /send-channel-message`: sends a Telegram message; requires `X-Gateway-Key`.

This Worker is not a general-purpose CDN proxy. CDN configuration and cache operations should use the PHP Cloudflare API client (or a separate narrowly scoped Worker when a future use case requires edge execution).

## Migration note

The legacy source remains in `s/CloudflareWorker/worker.js` until the rest of the source folder has been reviewed. The CMS copy is the maintained location going forward.
