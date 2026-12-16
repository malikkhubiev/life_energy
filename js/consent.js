/**
 * Согласие на аналитические cookies / Яндекс.Метрику.
 * Флаг window.__REQUIRE_COOKIE_CONSENT__ задаётся из config.php через js/consent.php.
 * true (по умолчанию, если флаг не задан) — баннер обязателен до трекинга.
 * false — Метрика и трекинг сразу, без баннера.
 */
(function () {
  const VERSION = 2;
  const LS_KEY = "pd_cookie_consent";
  const COOKIE = "pd_analytics";
  const YM_ID = 114593555;
  const YEAR = 365 * 24 * 60 * 60;

  const analyticsReady = [];
  let metrikaStarted = false;

  function requireConsent() {
    return window.__REQUIRE_COOKIE_CONSENT__ !== false;
  }

  function readCookie(name) {
    try {
      const m = document.cookie.match(
        new RegExp("(?:^|; )" + name.replace(/([.$?*|{}()[\]\\/+^])/g, "\\$1") + "=([^;]*)")
      );
      return m ? decodeURIComponent(m[1]) : "";
    } catch {
      return "";
    }
  }

  function writeCookie(name, value, maxAge) {
    try {
      document.cookie =
        name +
        "=" +
        encodeURIComponent(value) +
        "; path=/; max-age=" +
        maxAge +
        "; SameSite=Lax";
    } catch {}
  }

  function readState() {
    try {
      const raw = localStorage.getItem(LS_KEY);
      if (!raw) return null;
      const data = JSON.parse(raw);
      if (!data || data.v !== VERSION || typeof data.analytics !== "boolean") return null;
      return data;
    } catch {
      return null;
    }
  }

  function saveState(analytics) {
    const data = {
      v: VERSION,
      analytics: !!analytics,
      at: new Date().toISOString(),
    };
    try {
      localStorage.setItem(LS_KEY, JSON.stringify(data));
    } catch {}
    writeCookie(COOKIE, analytics ? "1" : "0", YEAR);
    return data;
  }

  function hasDecision() {
    if (!requireConsent()) return true;
    return !!readState();
  }

  function hasAnalytics() {
    if (!requireConsent()) return true;
    const st = readState();
    return !!(st && st.analytics);
  }

  function flushAnalyticsReady() {
    while (analyticsReady.length) {
      const fn = analyticsReady.shift();
      try {
        fn();
      } catch {}
    }
  }

  function loadMetrika() {
    if (metrikaStarted) return;
    metrikaStarted = true;
    (function (m, e, t, r, i, k, a) {
      m[i] =
        m[i] ||
        function () {
          (m[i].a = m[i].a || []).push(arguments);
        };
      m[i].l = 1 * new Date();
      for (var j = 0; j < document.scripts.length; j++) {
        if (document.scripts[j].src === r) return;
      }
      k = e.createElement(t);
      a = e.getElementsByTagName(t)[0];
      k.async = 1;
      k.src = r;
      a.parentNode.insertBefore(k, a);
    })(window, document, "script", "https://mc.yandex.ru/metrika/tag.js?id=" + YM_ID, "ym");

    ym(YM_ID, "init", {
      ssr: true,
      webvisor: true,
      clickmap: true,
      ecommerce: "dataLayer",
      referrer: document.referrer,
      url: location.href,
      accurateTrackBounce: true,
      trackLinks: true,
    });
  }

  function clearAnalyticsIds() {
    try {
      localStorage.removeItem("vs_vid");
      localStorage.removeItem("vs_dwell_sec");
    } catch {}
    try {
      document.cookie = "vs_vid=; path=/; max-age=0; SameSite=Lax";
    } catch {}
  }

  function applyAnalytics(enabled) {
    saveState(enabled);
    hideBanner();
    if (enabled) {
      loadMetrika();
      flushAnalyticsReady();
      try {
        document.dispatchEvent(new CustomEvent("site:analytics-consent", { detail: { ok: true } }));
      } catch {}
    } else {
      clearAnalyticsIds();
      try {
        document.dispatchEvent(new CustomEvent("site:analytics-consent", { detail: { ok: false } }));
      } catch {}
    }
  }

  function whenAnalytics(fn) {
    if (typeof fn !== "function") return;
    if (hasAnalytics()) {
      loadMetrika();
      try {
        fn();
      } catch {}
      return;
    }
    analyticsReady.push(fn);
  }

  function injectStyles() {
    if (document.getElementById("pd-consent-style")) return;
    const style = document.createElement("style");
    style.id = "pd-consent-style";
    style.textContent =
      "#pd-consent{position:fixed;left:auto;right:16px;bottom:16px;z-index:12000;width:min(360px,calc(100vw - 32px));margin:0;background:#fffdf9;color:#161411;border:1px solid rgba(22,20,17,.12);box-shadow:0 18px 48px rgba(22,20,17,.14);padding:16px 16px 14px;font:400 13px/1.5 Manrope,system-ui,sans-serif}" +
      "#pd-consent[hidden]{display:none!important}" +
      "#pd-consent h2{font:500 18px/1.2 'Cormorant Garamond',Georgia,serif;margin:0 0 6px;letter-spacing:-.02em}" +
      "#pd-consent p{margin:0 0 10px;color:#3f3a34}" +
      "#pd-consent a{color:#b07a3a}" +
      "#pd-consent .pd-actions{display:flex;flex-wrap:wrap;gap:8px;margin-top:4px}" +
      "#pd-consent button{appearance:none;border:0;cursor:pointer;font:600 10px/1 Manrope,system-ui,sans-serif;letter-spacing:.1em;text-transform:uppercase;padding:12px 14px}" +
      "#pd-consent .pd-accept{background:#161411;color:#f7f1e8}" +
      "#pd-consent .pd-reject{background:transparent;color:#161411;border:1px solid rgba(22,20,17,.22)}" +
      "#pd-consent-manage{position:fixed;right:14px;bottom:14px;z-index:11900;border:1px solid rgba(22,20,17,.16);background:rgba(247,244,239,.92);color:#6a635a;font:500 11px/1 Manrope,system-ui,sans-serif;letter-spacing:.08em;text-transform:uppercase;padding:10px 12px;cursor:pointer}" +
      "#pd-consent-manage[hidden]{display:none!important}" +
      "@media (max-width:560px){#pd-consent{right:10px;bottom:10px;width:min(300px,calc(100vw - 20px));padding:14px 12px}#pd-consent .pd-actions{flex-direction:column}#pd-consent button{width:100%}}";
    document.head.appendChild(style);
  }

  function bannerHtml() {
    return (
      '<aside id="pd-consent" role="dialog" aria-labelledby="pd-consent-title" aria-live="polite">' +
      '<h2 id="pd-consent-title">Файлы cookie и аналитика</h2>' +
      "<p>Мы используем необходимые технические средства работы сайта. Аналитические cookie и Яндекс.Метрику (включая вебвизор и карту кликов) включаем только после вашего согласия. Подробнее — в <a href=\"/privacy.html#cookies\">политике обработки персональных данных</a>.</p>" +
      '<div class="pd-actions">' +
      '<button type="button" class="pd-accept" data-pd="accept">Принять аналитику</button>' +
      '<button type="button" class="pd-reject" data-pd="reject">Только необходимые</button>' +
      "</div></aside>"
    );
  }

  function ensureBanner() {
    injectStyles();
    let el = document.getElementById("pd-consent");
    if (!el) {
      document.body.insertAdjacentHTML("beforeend", bannerHtml());
      el = document.getElementById("pd-consent");
      el.addEventListener("click", function (e) {
        const btn = e.target.closest("[data-pd]");
        if (!btn) return;
        const mode = btn.getAttribute("data-pd");
        if (mode === "accept") applyAnalytics(true);
        if (mode === "reject") applyAnalytics(false);
      });
    }
    let manage = document.getElementById("pd-consent-manage");
    if (!manage) {
      manage = document.createElement("button");
      manage.type = "button";
      manage.id = "pd-consent-manage";
      manage.textContent = "Cookie";
      manage.hidden = true;
      manage.addEventListener("click", openBanner);
      document.body.appendChild(manage);
    }
    return el;
  }

  function hideBanner() {
    const el = document.getElementById("pd-consent");
    if (el) el.hidden = true;
    const manage = document.getElementById("pd-consent-manage");
    if (manage) manage.hidden = false;
  }

  function openBanner() {
    const el = ensureBanner();
    el.hidden = false;
    const manage = document.getElementById("pd-consent-manage");
    if (manage) manage.hidden = true;
  }

  function boot() {
    if (!requireConsent()) {
      loadMetrika();
      flushAnalyticsReady();
      try {
        document.dispatchEvent(new CustomEvent("site:analytics-consent", { detail: { ok: true } }));
      } catch {}
      return;
    }
    injectStyles();
    if (hasAnalytics()) {
      loadMetrika();
      flushAnalyticsReady();
      ensureBanner();
      hideBanner();
      return;
    }
    if (hasDecision()) {
      ensureBanner();
      hideBanner();
      return;
    }
    ensureBanner();
  }

  window.SiteConsent = {
    VERSION,
    requireConsent,
    hasDecision,
    hasAnalytics,
    whenAnalytics,
    accept: function () {
      applyAnalytics(true);
    },
    reject: function () {
      applyAnalytics(false);
    },
    open: openBanner,
    loadMetrika: function () {
      if (hasAnalytics()) loadMetrika();
    },
  };

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", boot);
  } else {
    boot();
  }
})();
