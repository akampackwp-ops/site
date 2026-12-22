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
        "Content-Type, X-Gateway-Key, X-Telegram-Bot-Api-Secret-Token, X-Webhook-Setup-Key",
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
        const payload = text.split(/\s+/)[1] || "";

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
          ? "اتصال حساب تلگرام شما به پنل شما با موفقیت انجام شد. می‌توانید به پنل برگردید."
          : "ربات فعال است. برای اتصال حساب، از دکمه اتصال داخل پنل استفاده کنید.";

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

    // Send an article image through the shared Telegram bot.
    if (incoming.pathname === "/send-channel-photo") {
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

      const contentLength = Number(request.headers.get("Content-Length") || 0);
      if (contentLength > 10 * 1024 * 1024) {
        return json({ ok: false, error: "Upload is too large." }, 413);
      }

      try {
        const form = await request.formData();
        const channelId = String(form.get("channel_id") || "").trim();
        const caption = String(form.get("caption") || "");
        const photo = form.get("photo");
        if (!channelId || channelId.length > 200 || !(photo instanceof File)) {
          return json({ ok: false, error: "Channel or image is missing." }, 400);
        }
        if (!photo.type.startsWith("image/") || photo.size > 8 * 1024 * 1024) {
          return json({ ok: false, error: "Image type or size is not allowed." }, 400);
        }
        if (caption.length > 1024) {
          return json({ ok: false, error: "Caption is too long." }, 400);
        }

        const telegramForm = new FormData();
        telegramForm.set("chat_id", channelId);
        telegramForm.set("caption", caption);
        telegramForm.set("photo", photo, photo.name || "article-image");
        const telegramResponse = await fetch(
          `https://${TELEGRAM_HOST}/bot${env.TELEGRAM_BOT_TOKEN}/sendPhoto`,
          { method: "POST", body: telegramForm }
        );
        const telegramResult = await telegramResponse.json();
        if (!telegramResponse.ok || !telegramResult.ok) {
          return json(
            { ok: false, error: telegramResult.description || "Telegram photo send failed." },
            502
          );
        }
        return json({ ok: true, sent: true });
      } catch {
        return json({ ok: false, error: "Image upload processing failed." }, 400);
      }
    }

    return json({ ok: false, error: "Not found." }, 404);
  },
};
