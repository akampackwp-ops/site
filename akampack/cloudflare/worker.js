
const TELEGRAM_HOST = "api.telegram.org";
const WEBHOOK_PATH = "/telegram-webhook";
const BUILD_ID = "kavehai-shared-gateway-v3";

async function createHmac(value, secret) {
  const encoder = new TextEncoder();
  const key = await crypto.subtle.importKey(
    "raw",
    encoder.encode(secret),
    { name: "HMAC", hash: "SHA-256" },
    false,
    ["sign"]
  );
  const signature = await crypto.subtle.sign(
    "HMAC",
    key,
    encoder.encode(value)
  );
  return Array.from(new Uint8Array(signature))
    .map(byte => byte.toString(16).padStart(2, "0"))
    .join("")
    .slice(0, 32);
}

function safeEqual(a, b) {
  if (
    typeof a !== "string" ||
    typeof b !== "string" ||
    a.length !== b.length
  ) return false;

  let result = 0;
  for (let i = 0; i < a.length; i++) {
    result |= a.charCodeAt(i) ^ b.charCodeAt(i);
  }
  return result === 0;
}

function isAuthorized(request, secret, headerName = "X-Gateway-Key") {
  if (typeof secret !== "string" || secret.length === 0) return false;
  return safeEqual(request.headers.get(headerName) || "", secret);
}

function jsonResponse(data, status = 200, corsHeaders = {}) {
  return new Response(JSON.stringify(data), {
    status,
    headers: {
      ...corsHeaders,
      "Content-Type": "application/json; charset=utf-8",
      "Cache-Control": "no-store"
    }
  });
}

/*
 * Only the Google APIs required by the CMS are allowed.
 * Arbitrary external URLs are rejected.
 */
function isAllowedGoogleUrl(rawUrl) {
  let url;

  try {
    url = new URL(rawUrl);
  } catch {
    return false;
  }

  if (
    url.protocol !== "https:" ||
    url.username ||
    url.password ||
    url.port ||
    url.hash
  ) return false;

  const host = url.hostname.toLowerCase();
  const path = url.pathname;

  if (host === "oauth2.googleapis.com") {
    return path === "/token";
  }

  if (host === "analyticsadmin.googleapis.com") {
    return path === "/v1beta/accountSummaries";
  }

  if (host === "analyticsdata.googleapis.com") {
    return /^\/v1beta\/properties\/[0-9]+:runReport$/.test(path);
  }

  if (host === "www.googleapis.com") {
    return (
      path === "/webmasters/v3/sites" ||
      /^\/webmasters\/v3\/sites\/[^/]+\/searchAnalytics\/query$/.test(path) ||
      /^\/webmasters\/v3\/sites\/[^/]+\/sitemaps$/.test(path)
    );
  }

  if (host === "searchconsole.googleapis.com") {
    return path === "/v1/urlInspection/index:inspect";
  }

  return false;
}

async function handleGoogleProxy(request, env, json, corsHeaders) {
  if (request.method !== "POST") {
    return json({ ok: false, error: "Method not allowed." }, 405);
  }

  if (
    typeof env.GATEWAY_KEY !== "string" ||
    env.GATEWAY_KEY.length === 0
  ) {
    return json({
      ok: false,
      error: "Gateway secret is missing.",
      code: "GATEWAY_KEY_MISSING",
      buildId: BUILD_ID,
      environment: env.DIAG_ENV || "production"
    }, 503);
  }

  if (!isAuthorized(request, env.GATEWAY_KEY)) {
    return json({
      ok: false,
      error: "Unauthorized."
    }, 401);
  }

  let payload;

  try {
    const raw = await request.text();

    if (raw.length > 1024 * 1024) {
      return json({ ok: false, error: "Request is too large." }, 413);
    }

    payload = JSON.parse(raw);
  } catch {
    return json({ ok: false, error: "Invalid JSON." }, 400);
  }

  const targetUrl = payload?.url;
  const method = String(payload?.method || "GET").toUpperCase();

  if (typeof targetUrl !== "string" || !isAllowedGoogleUrl(targetUrl)) {
    return json({
      ok: false,
      error: "Google API URL is not allowed."
    }, 403);
  }

  if (!["GET", "POST"].includes(method)) {
    return json({
      ok: false,
      error: "HTTP method is not allowed."
    }, 405);
  }

  const target = new URL(targetUrl);
  const isTokenRequest =
    target.hostname === "oauth2.googleapis.com" &&
    target.pathname === "/token";

  const headers = new Headers({
    "Accept": "application/json"
  });

  let body;

  if (isTokenRequest) {
    if (method !== "POST" || !payload.form || typeof payload.form !== "object") {
      return json({
        ok: false,
        error: "OAuth token request requires form data."
      }, 400);
    }

    const form = new URLSearchParams();

    for (const [key, value] of Object.entries(payload.form)) {
      if (
        typeof value !== "string" &&
        typeof value !== "number" &&
        typeof value !== "boolean"
      ) {
        return json({
          ok: false,
          error: "Invalid OAuth form field."
        }, 400);
      }
      form.set(key, String(value));
    }

    headers.set("Content-Type", "application/x-www-form-urlencoded");
    body = form.toString();
  } else {
    const accessToken = payload.access_token;

    if (
      typeof accessToken !== "string" ||
      accessToken.length < 10 ||
      accessToken.length > 10000 ||
      /[\r\n]/.test(accessToken)
    ) {
      return json({
        ok: false,
        error: "Google access token is missing or invalid."
      }, 400);
    }

    headers.set("Authorization", `Bearer ${accessToken}`);

    if (method === "POST") {
      if (
        payload.body === undefined ||
        payload.body === null ||
        typeof payload.body !== "object"
      ) {
        return json({
          ok: false,
          error: "Google API request body is missing."
        }, 400);
      }

      headers.set("Content-Type", "application/json");
      body = JSON.stringify(payload.body);
    }
  }

  try {
    const response = await fetch(target.toString(), {
      method,
      headers,
      body,
      redirect: "manual",
      signal: AbortSignal.timeout(90000)
    });

    // Never follow redirects to an unverified destination.
    if (response.status >= 300 && response.status < 400) {
      return json({
        ok: false,
        error: "Google API redirect was blocked."
      }, 502);
    }

    const responseText = await response.text();

    if (responseText.length > 8 * 1024 * 1024) {
      return json({
        ok: false,
        error: "Google API response is too large."
      }, 502);
    }

    return json({
      status: response.status,
      body: responseText
    });
  } catch (error) {
    return json({
      ok: false,
      error: "Google API connection failed.",
      detail: String(error?.message || "Network error")
    }, 502);
  }
}

export default {
  async fetch(request, env) {
    const corsHeaders = {
      "Access-Control-Allow-Origin": "*",
      "Access-Control-Allow-Methods": "GET, POST, OPTIONS",
      "Access-Control-Allow-Headers":
        "Content-Type, X-Gateway-Key, X-Telegram-Bot-Api-Secret-Token, X-Webhook-Setup-Key"
    };

    const json = (data, status = 200) =>
      jsonResponse(data, status, corsHeaders);

    if (request.method === "OPTIONS") {
      return new Response(null, {
        status: 204,
        headers: corsHeaders
      });
    }

    const incoming = new URL(request.url);

    // Health check
    if (incoming.pathname === "/health") {
      if (request.method !== "GET") {
        return json({ ok: false, error: "Method not allowed." }, 405);
      }

      if (!env.GATEWAY_KEY) {
        return json({
          ok: false,
          service: "kavehai",
          authenticated: false,
          error: "Gateway secret is missing.",
          buildId: BUILD_ID,
          environment: env.DIAG_ENV || "production"
        }, 503);
      }

      if (!isAuthorized(request, env.GATEWAY_KEY)) {
        return json({
          ok: false,
          service: "kavehai",
          authenticated: false,
          error: "Unauthorized.",
          buildId: BUILD_ID,
          environment: env.DIAG_ENV || "production"
        }, 401);
      }

      return json({
        ok: true,
        service: "kavehai",
        authenticated: true,
        googleProxy: Boolean(env.GATEWAY_KEY),
        buildId: BUILD_ID,
        environment: env.DIAG_ENV || "production"
      });
    }

    // Google API Proxy
    if (incoming.pathname === "/google-proxy") {
      return handleGoogleProxy(request, env, json, corsHeaders);
    }

    // Register Telegram webhook
    if (incoming.pathname === "/setup-webhook") {
      if (request.method !== "POST") {
        return json({ ok: false, error: "Method not allowed." }, 405);
      }

      if (!isAuthorized(
        request,
        env.WEBHOOK_SETUP_KEY,
        "X-Webhook-Setup-Key"
      )) {
        return json({ ok: false, error: "Unauthorized." }, 401);
      }

      if (!env.TELEGRAM_BOT_TOKEN || !env.TELEGRAM_WEBHOOK_SECRET) {
        return json({
          ok: false,
          error: "Telegram secrets are missing."
        }, 503);
      }

      try {
        const response = await fetch(
          `https://${TELEGRAM_HOST}/bot${env.TELEGRAM_BOT_TOKEN}/setWebhook`,
          {
            method: "POST",
            headers: { "Content-Type": "application/json" },
            body: JSON.stringify({
              url: `${incoming.origin}${WEBHOOK_PATH}`,
              secret_token: env.TELEGRAM_WEBHOOK_SECRET,
              allowed_updates: ["message"],
              drop_pending_updates: false
            })
          }
        );

        return new Response(response.body, {
          status: response.status,
          headers: {
            ...corsHeaders,
            "Content-Type": "application/json",
            "Cache-Control": "no-store"
          }
        });
      } catch {
        return json({
          ok: false,
          error: "Telegram webhook setup failed."
        }, 502);
      }
    }

    // Telegram webhook
    if (incoming.pathname === WEBHOOK_PATH) {
      if (request.method !== "POST") {
        return json({ ok: false, error: "Method not allowed." }, 405);
      }

      if (!isAuthorized(
        request,
        env.TELEGRAM_WEBHOOK_SECRET,
        "X-Telegram-Bot-Api-Secret-Token"
      )) {
        return json({ ok: false, error: "Unauthorized." }, 401);
      }

      if (!env.TELEGRAM_USERS || !env.TELEGRAM_BOT_TOKEN) {
        return json({
          ok: false,
          error: "Telegram configuration is missing."
        }, 503);
      }

      if (!env.GATEWAY_KEY) {
        return json({
          ok: false,
          error: "Gateway key is missing."
        }, 503);
      }

      try {
        const update = await request.json();

        if (update.my_chat_member) {
          return json({ ok: true, ignored: true });
        }

        const message = update.message;

        if (!message?.from || !message?.chat) {
          return json({ ok: true, ignored: true });
        }

        const text = (message.text || "").trim();

        if (!text.startsWith("/start")) {
          return json({ ok: true, ignored: true });
        }

        const user = message.from;
        const chat = message.chat;
        const payload = text.split(/\s+/)[1] || "";

        let appUserId = null;
        let connected = false;

        const payloadMatch = payload.match(/^u([0-9]+)_([a-f0-9]{32})$/);

        if (payloadMatch) {
          const requestedUserId = payloadMatch[1];
          const suppliedSignature = payloadMatch[2];

          const expectedSignature = await createHmac(
            requestedUserId,
            env.GATEWAY_KEY
          );

          if (safeEqual(suppliedSignature, expectedSignature)) {
            appUserId = requestedUserId;
            connected = true;
          }
        }

        const userData = {
          telegram_id: user.id,
          chat_id: chat.id,
          first_name: user.first_name || "",
          last_name: user.last_name || "",
          username: user.username || "",
          language_code: user.language_code || "",
          connected_at: new Date().toISOString(),
          app_user_id: appUserId,
          connected_to_panel: connected
        };

        await env.TELEGRAM_USERS.put(
          `telegram:${user.id}`,
          JSON.stringify(userData)
        );

        if (connected && appUserId) {
          const previousLink = await env.TELEGRAM_USERS.get(
            `app_user:${appUserId}`
          );

          if (previousLink) {
            try {
              const previous = JSON.parse(previousLink);

              if (
                previous.telegram_id &&
                String(previous.telegram_id) !== String(user.id)
              ) {
                await env.TELEGRAM_USERS.delete(
                  `telegram:${previous.telegram_id}`
                );
              }
            } catch {
              // Ignore malformed previous mapping.
            }
          }

          await env.TELEGRAM_USERS.put(
            `app_user:${appUserId}`,
            JSON.stringify({
              app_user_id: appUserId,
              telegram_id: user.id,
              chat_id: chat.id,
              username: user.username || "",
              connected_at: userData.connected_at
            })
          );
        }

        const replyText = connected
          ? "اتصال حساب تلگرام شما به Kaveh AI با موفقیت انجام شد. می‌توانید به پنل برگردید."
          : "ربات Kaveh AI فعال است. برای اتصال حساب، از دکمه اتصال داخل پنل استفاده کنید.";

        await fetch(
          `https://${TELEGRAM_HOST}/bot${env.TELEGRAM_BOT_TOKEN}/sendMessage`,
          {
            method: "POST",
            headers: { "Content-Type": "application/json" },
            body: JSON.stringify({
              chat_id: chat.id,
              text: replyText
            })
          }
        );

        return json({
          ok: true,
          saved: true,
          connected_to_panel: connected
        });
      } catch {
        return json({
          ok: false,
          error: "Webhook processing failed."
        }, 500);
      }
    }

    // Send Telegram channel message
    if (incoming.pathname === "/send-channel-message") {
      if (request.method !== "POST") {
        return json({ ok: false, error: "Method not allowed." }, 405);
      }

      if (!isAuthorized(request, env.GATEWAY_KEY)) {
        return json({ ok: false, error: "Unauthorized." }, 401);
      }

      if (!env.TELEGRAM_BOT_TOKEN) {
        return json({
          ok: false,
          error: "Telegram bot token is missing."
        }, 503);
      }

      try {
        const body = await request.json();
        const channelId = String(body?.channel_id ?? "").trim();
        const messageText = String(body?.text ?? "").trim();

        if (!channelId) {
          return json({ ok: false, error: "Channel ID is missing." }, 400);
        }

        if (!messageText) {
          return json({ ok: false, error: "Message text is missing." }, 400);
        }

        if (messageText.length > 4000) {
          return json({ ok: false, error: "Message is too long." }, 400);
        }

        const telegramResponse = await fetch(
          `https://${TELEGRAM_HOST}/bot${env.TELEGRAM_BOT_TOKEN}/sendMessage`,
          {
            method: "POST",
            headers: { "Content-Type": "application/json" },
            body: JSON.stringify({
              chat_id: channelId,
              text: messageText
            })
          }
        );

        const telegramResult = await telegramResponse.json();

        if (!telegramResponse.ok || !telegramResult.ok) {
          return json({
            ok: false,
            error: telegramResult.description || "Telegram send failed."
          }, 502);
        }

        return json({ ok: true, sent: true });
      } catch {
        return json({
          ok: false,
          error: "Invalid JSON or message processing failed."
        }, 400);
      }
    }

    return json({
      ok: false,
      service: "kavehai",
      error: "Not found.",
      buildId: BUILD_ID
    }, 404);
  }
};
