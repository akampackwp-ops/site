# Cloudflare integration

This directory contains the shared Cloudflare integration layer for the CMS.

## Components

- `api.php`: a small PHP client for the Cloudflare REST API. It can be reused by modules that need zone, DNS, cache, or other Cloudflare API operations.
- `worker.js`: the shared `kavehai` Worker source. Telegram routes are active; a restricted Google reporting proxy route will be added to this same Worker.
- `services/telegram/gateway.php`: the single PHP interface for modules that send Telegram messages or images through the Worker. Modules must not know the Worker URL or Gateway header.
- `wrangler.toml.example`: a deployment template. Replace the placeholder KV namespace ID with the namespace created in your Cloudflare account.

## Secrets and bindings

The shared Worker uses these secrets:

- `TELEGRAM_BOT_TOKEN`
- `TELEGRAM_WEBHOOK_SECRET`
- `WEBHOOK_SETUP_KEY`
- `GATEWAY_KEY` (Telegram requests only)\n- `GOOGLE_PROXY_KEY` (Google proxy requests only; add this when the Google route is deployed)

It also expects a KV namespace binding named `TELEGRAM_USERS`.

Do not commit real tokens, account identifiers, private keys, or production KV namespace IDs. Configure secrets with Wrangler or the Cloudflare dashboard.

The CMS Connections tab stores one shared Worker URL for Telegram and Google. The Telegram bot username and the two service keys remain separate. Set the URL to the deployed `https://<worker>.<account>.workers.dev` origin and the bot username without `@`. Do not put secrets in browser code or source control. The PHP Cloudflare API client expects the Cloudflare API token to be passed by the caller. The caller must retrieve it from the CMS private secret store; do not store it in this directory or expose it to browser JavaScript. Create a token with only the permissions needed for the requested operation.

## Routes exposed by the shared Worker

- `POST /setup-webhook`: registers the Telegram webhook; requires `X-Webhook-Setup-Key`.
- `POST /telegram-webhook`: receives Telegram updates; validates Telegram's secret-token header.
- `POST /send-channel-message`: sends a Telegram message; requires `X-Gateway-Key`.
- `POST /send-channel-photo`: sends a Telegram image with an optional caption; requires `X-Gateway-Key`.

The Google reporting proxy will only forward requests to explicitly allowlisted Google OAuth and Analytics/Search Console API hosts and paths. It must not become a general-purpose URL proxy. CDN configuration and cache operations should use the PHP Cloudflare API client.

## Migration note

The Worker source has been centralized here. Legacy PHP modules call the shared `services/telegram/gateway.php` interface; the old Worker copy under `s/` is removed. The generic secret-store and dashboard setting remain in their existing locations because they are shared CMS infrastructure, not Worker implementation.


## CMS connection settings

The administrator can manage the Telegram Worker URL, Telegram bot username, and
`GATEWAY_KEY` from **Admin → Settings → Connections**. The Google Proxy URL and
its separate `GOOGLE_PROXY_KEY` can also be stored there in preparation for the
dedicated Google reporting Worker. Secret values are encrypted in the private
CMS integrations directory and are never rendered back into the settings form.
Leaving a secret field empty preserves its currently saved value.

The Google Proxy fields are configuration storage only at this stage. The
dedicated Google Worker endpoint and the Google Reports HTTP client have not
yet been connected to them.
