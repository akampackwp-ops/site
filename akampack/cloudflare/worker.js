const TELEGRAM_HOST = "api.telegram.org";
const WEBHOOK_PATH = "/telegram-webhook";

async function createHmac(value, secret) {
  const encoder = new TextEncoder();
  const key = await crypto.subtle.importKey(
    "raw",
    encoder.encode(secret),
    { name: "HMAC", hash: "SHA-256" },
    false,
    ["sign"]
  );
  const signature = await crypto.subtle.sign("HMAC", key, encoder.encode(value));
  return Array.from(new Uint8Array(signature))
    .map((byte) => byte.toString(16).padStart(2, "0"))
    .join("")
    .slice(0, 32);
}

function safeEqual(a, b) {
  if (typeof a !== "string" || typeof b !== "string" || a.length !== b.length) {
    return false;
  }
  let result = 0;
  for (let i = 0; i < a.length; i++) {
    result |= a.charCodeAt(i) ^ b.charCodeAt(i);
  }
  return result === 0;
}

export default {
  async fetch(request, env) {
    const corsHeaders = {
      "Access-Control-Allow-Origin": "*",
      "Access-Control-Allow-Methods": "GET, POST",
      "Access-Control-Allow-Headers":
        "Content-Type, X-Gateway-Key, X-Google-Proxy-Key, X-Telegram-Bot-Api-Secret-Token, X-Webhook-Setup-Key",
    };

    const json = (data, status = 200) =>
      new Response(JSON.stringify(data), {
        status,
        headers: {
          ...corsHeaders,
          "Content-Type": "application/json; charset=utf-8",
          "Cache-Control": "no-store",
        },
      });

    if (request.method === "OPTIONS") {
      return new Response(null, { headers: corsHeaders });
    }

    const incoming = new URL(request.url);

    // Authenticated health check used by the CMS connection indicator.
    if (incoming.pathname === "/health") {
      if (request.method !== "GET") {
        return json({ ok: false, error: "Method not allowed." }, 405);
      }

      if (!env.GATEWAY_KEY) {
        return json({ ok: false, error: "Gateway key is not configured." }, 503);
      }

      const suppliedKey = request.headers.get("X-Gateway-Key") || "";
      if (!safeEqual(suppliedKey, env.GATEWAY_KEY)) {
        return json({ ok: false, error: "Unauthorized." }, 401);
      }

      return json({ ok: true, service: "kavehai", authenticated: true });
    }


    // Restricted Google API proxy. Only endpoints used by Google Reports are reachable.
    if (incoming.pathname === "/google-proxy") {
      if (request.method !== "POST") return json({ ok: false, error: "Method not allowed." }, 405);
      if (!env.GOOGLE_PROXY_KEY) return json({ ok: false, error: "Google proxy key is not configured." }, 503);
      const suppliedKey = request.headers.get("X-Google-Proxy-Key") || "";
      if (!safeEqual(suppliedKey, env.GOOGLE_PROXY_KEY)) return json({ ok: false, error: "Unauthorized." }, 401);

      try {
        const rawRequest = await request.text();
        if (rawRequest.length > 1024 * 1024) return json({ ok: false, error: "Request is too large." }, 413);
        const payload = JSON.parse(rawRequest);
        const target = new URL(String(payload?.url || ""));
        const method = String(payload?.method || "GET").toUpperCase();
        if (target.protocol !== "https:" || (target.port && target.port !== "443")
          || target.username || target.password || target.hash || !["GET", "POST"].includes(method)) {
          return json({ ok: false, error: "Google request is not allowed." }, 400);
        }

        const host = target.hostname.toLowerCase(), path = target.pathname;
        const isOAuth = host === "oauth2.googleapis.com" && path === "/token" && method === "POST";
        const isAnalyticsAdmin = host === "analyticsadmin.googleapis.com"
          && method === "GET" && path === "/v1beta/accountSummaries";
        const isAnalyticsData = host === "analyticsdata.googleapis.com"
          && method === "POST" && /^\/v1beta\/properties\/[0-9]{5,20}:runReport$/.test(path);
        const isSearchConsole = host === "www.googleapis.com"
          && ((method === "GET" && (/^\/webmasters\/v3\/sites$/.test(path) || /^\/webmasters\/v3\/sites\/[^/]+\/sitemaps$/.test(path)))
            || (method === "POST" && /^\/webmasters\/v3\/sites\/[^/]+\/searchAnalytics\/query$/.test(path)));
        const isUrlInspection = host === "searchconsole.googleapis.com" && method === "POST"
          && path === "/v1/urlInspection/index:inspect";
        if (!(isOAuth || isAnalyticsAdmin || isAnalyticsData || isSearchConsole || isUrlInspection)) {
          return json({ ok: false, error: "Google endpoint is not allowlisted." }, 403);
        }

        const headers = { Accept: "application/json" };
        let body;
        if (isOAuth) {
          const form = payload?.form;
          if (!form || typeof form !== "object" || Array.isArray(form)) return json({ ok: false, error: "OAuth form data is required." }, 400);
          const allowedFields = new Set(["client_id", "client_secret", "code", "code_verifier", "redirect_uri", "grant_type", "refresh_token"]);
          const formData = new URLSearchParams();
          for (const [key, value] of Object.entries(form)) {
            if (!allowedFields.has(key) || typeof value !== "string" || value.length > 8192) {
              return json({ ok: false, error: "OAuth form field is not allowed." }, 400);
            }
            formData.set(key, value);
          }
          body = formData.toString();
          headers["Content-Type"] = "application/x-www-form-urlencoded";
        } else {
          const accessToken = String(payload?.access_token || "");
          if (!accessToken || accessToken.length > 8192 || /[\r\n]/.test(accessToken)) {
            return json({ ok: false, error: "Google access token is missing or invalid." }, 400);
          }
          headers.Authorization = "Bearer " + accessToken;
          if (method === "POST") {
            if (!payload.body || typeof payload.body !== "object" || Array.isArray(payload.body)) {
              return json({ ok: false, error: "Google API request body is required." }, 400);
            }
            body = JSON.stringify(payload.body);
            headers["Content-Type"] = "application/json";
          }
        }

        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 45000);
        let upstream;
        try {
          upstream = await fetch(target.toString(), { method, headers, body, redirect: "manual", signal: controller.signal });
        } finally {
          clearTimeout(timeout);
        }
        const responseText = await upstream.text();
        if (responseText.length > 9 * 1024 * 1024) return json({ ok: false, error: "Google response is too large." }, 502);
        return json({ status: upstream.status, body: responseText, content_type: upstream.headers.get("Content-Type") || "" });
      } catch (error) {
        return json({ ok: false, error: error?.name === "AbortError" ? "Google request timed out." : "Google proxy request failed." }, 502);
      }
    }

    // Register Telegram webhook
    if (incoming.pathname === "/setup-webhook") {
      if (request.method !== "POST") {
        return json({ ok: false, error: "Method not allowed." }, 405);
      }

      if (
        !env.WEBHOOK_SETUP_KEY ||
        request.headers.get("X-Webhook-Setup-Key") !== env.WEBHOOK_SETUP_KEY
      ) {
        return json({ ok: false, error: "Unauthorized." }, 401);
      }

      if (!env.TELEGRAM_BOT_TOKEN || !env.TELEGRAM_WEBHOOK_SECRET) {
        return json({ ok: false, error: "Telegram secrets are missing." }, 503);
      }

      const response = await fetch(
        `https://${TELEGRAM_HOST}/bot${env.TELEGRAM_BOT_TOKEN}/setWebhook`,
        {
          method: "POST",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify({
            url: `${incoming.origin}${WEBHOOK_PATH}`,
            secret_token: env.TELEGRAM_WEBHOOK_SECRET,
            allowed_updates: ["message"],
            drop_pending_updates: false,
          }),
        }
      );

      return new Response(response.body, {
        status: response.status,
        headers: {
          ...corsHeaders,
          "Content-Type": "application/json",
          "Cache-Control": "no-store",
        },
      });
    }

    // Receive Telegram webhook messages
    if (incoming.pathname === WEBHOOK_PATH) {
      if (request.method !== "POST") {
        return json({ ok: false, error: "Method not allowed." }, 405);
      }

      if (
        !env.TELEGRAM_WEBHOOK_SECRET ||
        request.headers.get("X-Telegram-Bot-Api-Secret-Token") !==
          env.TELEGRAM_WEBHOOK_SECRET
      ) {
        return json({ ok: false, error: "Unauthorized." }, 401);
      }

      if (!env.TELEGRAM_USERS || !env.TELEGRAM_BOT_TOKEN) {
        return json({ ok: false, error: "Telegram configuration is missing." }, 503);
      }

      if (!env.GATEWAY_KEY) {
        return json({ ok: false, error: "Gateway key is missing." }, 503);
      }

      try {
        const update = await request.json();

        // Channel membership updates are not used for connecting channels.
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
        const payload = text.split(/\\s+/)[1] || "";

        let appUserId = null;
        let connected = false;
        const payloadMatch = payload.match(/^u([0-9]+)_([a-f0-9]{32})$/);

        if (payloadMatch) {
          const requestedUserId = payloadMatch[1];
          const suppliedSignature = payloadMatch[2];
          const expectedSignature = await createHmac(requestedUserId, env.GATEWAY_KEY);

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
          connected_to_panel: connected,
        };

        await env.TELEGRAM_USERS.put(
          `telegram:${user.id}`,
          JSON.stringify(userData)
        );

        if (connected && appUserId) {
          const previousLink = await env.TELEGRAM_USERS.get(`app_user:${appUserId}`);

          if (previousLink) {
            try {
              const previous = JSON.parse(previousLink);
              if (
                previous.telegram_id &&
                String(previous.telegram_id) !== String(user.id)
              ) {
                await env.TELEGRAM_USERS.delete(`telegram:${previous.telegram_id}`);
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
              connected_at: userData.connected_at,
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
            body: JSON.stringify({ chat_id: chat.id, text: replyText }),
          }
        );

        return json({ ok: true, saved: true, connected_to_panel: connected });
      } catch {
        return json({ ok: false, error: "Webhook processing failed." }, 500);
      }
    }

    // Send a test or regular message directly to the channel ID supplied by the panel.
    if (incoming.pathname === "/send-channel-message") {
      if (request.method !== "POST") {
        return json({ ok: false, error: "Method not allowed." }, 405);
      }

      if (
        !env.GATEWAY_KEY ||
        request.headers.get("X-Gateway-Key") !== env.GATEWAY_KEY
      ) {
        return json({ ok: false, error: "Unauthorized." }, 401);
      }

      if (!env.TELEGRAM_BOT_TOKEN) {
        return json({ ok: false, error: "Telegram bot token is missing." }, 503);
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
              text: messageText,
            }),
          }
        );

        const telegramResult = await telegramResponse.json();

        if (!telegramResponse.ok || !telegramResult.ok) {
          return json(
            {
              ok: false,
              error: telegramResult.description || "Telegram send failed.",
            },
            502
          );
        }

        return json({ ok: true, sent: true });
      } catch (error) {
        return json(
          { ok: false, error: "Invalid JSON or message processing failed." },
          400
        );
      }
    }

    return json({ ok: false, error: "Not found." }, 404);
  },
};
