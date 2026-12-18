const YM = 114593555;
const PAGE_LANDING = window.PAGE_LANDING || "home";

function qsUtm(){
  const qs = new URLSearchParams(location.search);
  return {
    yclid: qs.get("yclid") || "",
    utm_source: qs.get("utm_source") || "",
    utm_medium: qs.get("utm_medium") || "",
    utm_campaign: qs.get("utm_campaign") || "",
    utm_content: qs.get("utm_content") || "",
    utm_term: qs.get("utm_term") || ""
  };
}

function isProdHost(){
  try {
    const h = (location.hostname || "").toLowerCase();
    return h === "malik-khubiev.ru" || h === "www.malik-khubiev.ru";
  } catch {
    return false;
  }
}

function shouldCountConversion(){
  if (!isProdHost()) return false;
  try {
    const qs = new URLSearchParams(location.search);
    if (qs.get("noconvert") === "1" || qs.get("test") === "1") return false;
  } catch {}
  return true;
}

function ymGoal(name, price){
  if (!shouldCountConversion()) return;
  if (typeof ym !== "function") return;
  const params = price != null ? {order_price: price, currency: "RUB"} : undefined;
  ym(YM, "reachGoal", name, params);
}

function getClientID(){
  return new Promise(resolve => {
    if (typeof ym !== "function") return resolve("");
    try { ym(YM, "getClientID", id => resolve(id || "")); }
    catch { resolve(""); }
    setTimeout(() => resolve(""), 1200);
  });
}

function runWhenAnalytics(fn){
  if (window.SiteConsent && typeof window.SiteConsent.whenAnalytics === "function") {
    window.SiteConsent.whenAnalytics(fn);
    return;
  }
  // Без consent.js аналитику не запускаем.
}

runWhenAnalytics(function(){
  if (PAGE_LANDING === "vstrecha") {
    ymGoal("view_vstrecha", 20);
  }
});

/** Дубль отметки перехода квиз→сайт: beacon с результата может не дойти. */
(function markQuizSiteArrival(){
  if (PAGE_LANDING !== "home") return;
  try {
    const qs = new URLSearchParams(location.search);
    if (qs.get("from") !== "quiz") return;
    const qid = parseInt(qs.get("qid") || "0", 10) || 0;
    if (!qid) return;
    const key = "quiz_site_click_" + qid;
    if (sessionStorage.getItem(key)) return;
    sessionStorage.setItem(key, "1");
    const body = new URLSearchParams({ id: String(qid) }).toString();
    fetch("/api/quiz_site_click.php", {
      method: "POST",
      headers: { "Content-Type": "application/x-www-form-urlencoded;charset=UTF-8" },
      body,
      keepalive: true,
      credentials: "same-origin"
    }).catch(() => {});
  } catch {}
})();

function formatRuPhone(raw){
  let d = String(raw || "").replace(/\D/g, "");
  if (!d) return "";
  if (d[0] === "8") d = "7" + d.slice(1);
  if (d[0] !== "7") d = "7" + d;
  d = d.slice(0, 11);
  const a = d.slice(1, 4);
  const b = d.slice(4, 7);
  const c = d.slice(7, 9);
  const e = d.slice(9, 11);
  let out = "+7";
  if (a) out += " (" + a;
  if (a.length === 3) out += ")";
  if (b) out += " " + b;
  if (c) out += "-" + c;
  if (e) out += "-" + e;
  return out;
}

function leadFieldValid(input){
  if (!input) return false;
  const name = input.name;
  const val = (input.value || "").trim();
  if (name === "name") return val.length >= 2;
  if (name === "email") return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(val);
  if (name === "phone") {
    const digits = val.replace(/\D/g, "");
    return digits.length === 11 && digits[0] === "7";
  }
  return val.length > 0;
}

function syncLeadField(field, opts){
  const input = field && field.querySelector("input");
  if (!input) return false;
  const soft = opts && opts.soft;
  const empty = !(input.value || "").trim();
  const ok = leadFieldValid(input);
  field.classList.toggle("is-valid", ok);
  if (ok || (soft && empty)) field.classList.remove("is-invalid");
  else if (!soft) field.classList.add("is-invalid");
  return ok;
}

function leadConsentsOk(form){
  // Только required: рассылка добровольная и не блокирует заявку.
  const boxes = form.querySelectorAll(".lead-check input[type=checkbox][required]");
  if (!boxes.length) return true;
  let ok = true;
  boxes.forEach(box => {
    const wrap = box.closest(".lead-check");
    const checked = !!box.checked;
    if (wrap) wrap.classList.toggle("is-invalid", !checked);
    if (!checked) ok = false;
  });
  return ok;
}

function refreshLeadFormReady(form){
  const fields = form.querySelectorAll(".lead-field");
  let all = fields.length > 0;
  fields.forEach(field => {
    const input = field.querySelector("input");
    if (!leadFieldValid(input)) all = false;
  });
  form.querySelectorAll(".lead-check input[type=checkbox][required]").forEach(box => {
    if (!box.checked) all = false;
  });
  form.classList.toggle("is-ready", all);
  return all;
}

let smartCaptchaScriptPromise = null;

function loadSmartCaptchaScript(){
  if (window.smartCaptcha) return Promise.resolve();
  if (smartCaptchaScriptPromise) return smartCaptchaScriptPromise;
  smartCaptchaScriptPromise = new Promise((resolve, reject) => {
    const existing = document.querySelector('script[data-smartcaptcha]');
    if (existing) {
      existing.addEventListener("load", () => resolve());
      existing.addEventListener("error", () => reject(new Error("captcha script")));
      return;
    }
    const s = document.createElement("script");
    s.src = "https://smartcaptcha.cloud.yandex.ru/captcha.js";
    s.defer = true;
    s.dataset.smartcaptcha = "1";
    s.onload = () => resolve();
    s.onerror = () => reject(new Error("captcha script"));
    document.head.appendChild(s);
  });
  return smartCaptchaScriptPromise;
}

async function fetchFormGuard(){
  const r = await fetch("/api/form_token.php", {
    method: "GET",
    headers: {"Accept": "application/json"},
    cache: "no-store"
  });
  const data = await r.json().catch(() => ({}));
  if (!r.ok || !data.ok || !data.form_token || !data.smartcaptcha_client_key) {
    throw new Error(data.message || "form token");
  }
  return data;
}

async function ensureLeadCaptcha(form){
  if (form.__captchaReady) return form.__captchaReady;
  form.__captchaReady = (async () => {
    const guard = await fetchFormGuard();
    form.__formToken = guard.form_token;
    form.__formTokenAt = Date.now();
    form.__formTokenTtl = (Number(guard.ttl) || 1800) * 1000;

    await loadSmartCaptchaScript();
    // captcha.js кладёт API асинхронно
    let tries = 0;
    while (!window.smartCaptcha && tries < 40) {
      await new Promise(r => setTimeout(r, 50));
      tries += 1;
    }
    if (!window.smartCaptcha) throw new Error("smartCaptcha missing");

    const box = form.querySelector(".lead-captcha") || form.querySelector("#lead-captcha");
    if (!box) throw new Error("captcha container");
    box.innerHTML = "";
    form.__captchaWidgetId = window.smartCaptcha.render(box, {
      sitekey: guard.smartcaptcha_client_key,
      hl: "ru",
      callback: () => {
        const errEl = form.querySelector(".lead-error");
        if (errEl) errEl.hidden = true;
      }
    });
    return true;
  })().catch(err => {
    form.__captchaReady = null;
    throw err;
  });
  return form.__captchaReady;
}

async function refreshFormTokenIfNeeded(form){
  const ttl = form.__formTokenTtl || 1800000;
  const age = Date.now() - (form.__formTokenAt || 0);
  if (form.__formToken && age < ttl - 60000) return form.__formToken;
  const guard = await fetchFormGuard();
  form.__formToken = guard.form_token;
  form.__formTokenAt = Date.now();
  form.__formTokenTtl = (Number(guard.ttl) || 1800) * 1000;
  return form.__formToken;
}

function getSmartCaptchaToken(form){
  if (!window.smartCaptcha) return "";
  try {
    if (typeof form.__captchaWidgetId !== "undefined") {
      return window.smartCaptcha.getResponse(form.__captchaWidgetId) || "";
    }
    return window.smartCaptcha.getResponse() || "";
  } catch {
    return "";
  }
}

async function submitLeadForm(form){
  const nameInput = form.querySelector("[name=name]");
  const emailInput = form.querySelector("[name=email]");
  const phoneInput = form.querySelector("[name=phone]");
  const hpInput = form.querySelector("[name=website]");
  const name = (nameInput || {}).value || "";
  const email = (emailInput || {}).value || "";
  const phone = (phoneInput || {}).value || "";
  const errEl = form.querySelector(".lead-error");
  const btn = form.querySelector("[type=submit]");
  const btnLabel = (btn && btn.dataset.label) || (btn && btn.textContent) || "Записаться на личную встречу";
  if (btn && !btn.dataset.label) btn.dataset.label = btnLabel;
  function showErr(msg){
    if (errEl) { errEl.textContent = msg; errEl.hidden = false; }
  }
  if (errEl) errEl.hidden = true;

  form.querySelectorAll(".lead-field").forEach(field => syncLeadField(field, {soft: false}));

  if ((name || "").trim().length < 2) {
    showErr("Напиши, как к тебе обращаться");
    if (nameInput) nameInput.focus();
    return;
  }
  if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test((email || "").trim())) {
    showErr("Проверь адрес почты — на неё придёт подтверждение");
    if (emailInput) emailInput.focus();
    return;
  }
  if (((phone || "").replace(/\D/g, "")).length < 11) {
    showErr("Укажи телефон в формате +7 (900) 000-00-00");
    if (phoneInput) phoneInput.focus();
    return;
  }
  if (!leadConsentsOk(form)) {
    showErr("Нужно согласие на обработку персональных данных");
    const first = form.querySelector(".lead-check input:not(:checked)");
    if (first) first.focus();
    return;
  }

  const smartToken = getSmartCaptchaToken(form);
  if (!smartToken) {
    showErr("Отметь «Я не робот»");
    return;
  }

  const utm = qsUtm();
  const analyticsOk = !!(window.SiteConsent && window.SiteConsent.hasAnalytics && window.SiteConsent.hasAnalytics());
  const cid = analyticsOk ? await getClientID() : "";
  let visitorKey = "";
  if (analyticsOk) {
    try { visitorKey = localStorage.getItem("vs_vid") || ""; } catch {}
    if (typeof window.__vsTrackTouchForm === "function") {
      window.__vsTrackTouchForm();
    }
  }
  let timezone = "";
  try {
    timezone = (Intl.DateTimeFormat().resolvedOptions().timeZone) || "";
  } catch {}
  if (btn) { btn.disabled = true; btn.textContent = "Отправляем…"; }

  try {
    const formToken = await refreshFormTokenIfNeeded(form);
    const r = await fetch("/api/submit.php", {
      method: "POST",
      headers: {"Content-Type": "application/json"},
      body: JSON.stringify({
        name: name.trim(),
        email: email.trim(),
        phone: phone.trim(),
        website: (hpInput && hpInput.value) || "",
        form_token: formToken,
        "smart-token": smartToken,
        consent_pd: true,
        consent_pd_at: new Date().toISOString(),
        consent_version: "2026-12-07",
        consent_marketing: !!(form.querySelector('[name="consent_marketing"]') || {}).checked,
        analytics_consent: analyticsOk,
        metrika_client_id: cid,
        visitor_key: visitorKey,
        client: { timezone: timezone },
        ...utm,
        landing_url: location.href,
        referrer: document.referrer
      }),
      keepalive: true
    });
    const data = await r.json().catch(() => ({}));
    if (!r.ok || data.ok === false) {
      showErr(data.message || data.detail || "Не удалось отправить. Попробуй ещё раз.");
      if (btn) { btn.disabled = false; btn.textContent = btnLabel; }
      try {
        if (window.smartCaptcha && typeof form.__captchaWidgetId !== "undefined") {
          window.smartCaptcha.reset(form.__captchaWidgetId);
        }
      } catch {}
      return;
    }
  } catch {
    showErr("Нет связи с сервером. Проверь интернет и попробуй ещё раз.");
    if (btn) { btn.disabled = false; btn.textContent = btnLabel; }
    return;
  }

  form.innerHTML =
    '<div class="lead-thanks">' +
      '<p class="lead-thanks-title">Заявка принята</p>' +
      '<p class="lead-thanks-text">Скоро свяжемся и обсудим встречу.</p>' +
    '</div>';
}

document.querySelectorAll("form.js-lead-form").forEach(form => {
  const errEl = form.querySelector(".lead-error");

  form.querySelectorAll(".lead-field").forEach(field => {
    const input = field.querySelector("input");
    if (!input) return;

    input.addEventListener("input", () => {
      if (errEl) errEl.hidden = true;
      if (input.name === "phone") {
        const formatted = formatRuPhone(input.value);
        if (input.value !== formatted) {
          input.value = formatted;
        }
      }
      syncLeadField(field, {soft: true});
      refreshLeadFormReady(form);
    });

    input.addEventListener("focus", () => {
      if (input.name === "phone" && !(input.value || "").trim()) {
        input.value = "+7 (";
      }
    });

    input.addEventListener("blur", () => {
      if (input.name === "phone" && (input.value === "+7 (" || input.value === "+7")) {
        input.value = "";
      }
      syncLeadField(field, {soft: false});
      refreshLeadFormReady(form);
    });
  });

  form.querySelectorAll(".lead-check input[type=checkbox]").forEach(box => {
    box.addEventListener("change", () => {
      if (errEl) errEl.hidden = true;
      const wrap = box.closest(".lead-check");
      if (wrap) wrap.classList.toggle("is-invalid", !box.checked);
      refreshLeadFormReady(form);
    });
  });

  refreshLeadFormReady(form);
  ensureLeadCaptcha(form).catch(() => {
    if (errEl) {
      errEl.textContent = "Не удалось загрузить защиту формы. Обнови страницу.";
      errEl.hidden = false;
    }
  });

  form.addEventListener("submit", e => {
    e.preventDefault();
    submitLeadForm(form);
  });
});

document.addEventListener("yacounter" + YM + "inited", async () => {
  const utm = qsUtm();
  ym(YM, "userParams", {
    landing: PAGE_LANDING,
    has_yclid: utm.yclid ? "1" : "0",
    utm_source: utm.utm_source || "",
    utm_campaign: utm.utm_campaign || "",
    utm_content: utm.utm_content || "",
    utm_term: utm.utm_term || ""
  });
});

(function revealOnScroll(){
  const nodes = document.querySelectorAll(".reveal, .stagger");
  if (!nodes.length) return;
  const show = n => n.classList.add("in");
  if (!("IntersectionObserver" in window)) {
    nodes.forEach(show);
    return;
  }
  const io = new IntersectionObserver(entries => {
    entries.forEach(e => {
      if (!e.isIntersecting) return;
      show(e.target);
      io.unobserve(e.target);
    });
  }, {threshold: 0, rootMargin: "0px 0px -6% 0px"});
  nodes.forEach(n => io.observe(n));
  setTimeout(() => {
    nodes.forEach(n => { if (!n.classList.contains("in")) show(n); });
  }, 1200);
})();

/** Уникальные визиты: cookie + localStorage → /api/track.php
 *  Включается только после согласия на аналитику (SiteConsent). */
(function siteTraffic(){
  function startTraffic(){
  const COOKIE = "vs_vid";
  const LS_VID = "vs_vid";
  const LS_DWELL = "vs_dwell_sec";
  const YEAR = 365 * 24 * 60 * 60;

  function readCookie(name){
    try {
      const m = document.cookie.match(new RegExp("(?:^|; )" + name.replace(/([.$?*|{}()[\]\\/+^])/g, "\\$1") + "=([^;]*)"));
      return m ? decodeURIComponent(m[1]) : "";
    } catch { return ""; }
  }
  function writeCookie(name, value){
    try {
      document.cookie = name + "=" + encodeURIComponent(value) + "; path=/; max-age=" + YEAR + "; SameSite=Lax";
    } catch {}
  }
  function readStoredDwell(){
    try {
      return Math.max(0, parseInt(localStorage.getItem(LS_DWELL) || "0", 10) || 0);
    } catch { return 0; }
  }
  function writeStoredDwell(sec){
    try {
      localStorage.setItem(LS_DWELL, String(Math.max(0, Math.floor(sec))));
    } catch {}
  }
  function visitorId(){
    let id = "";
    try { id = localStorage.getItem(LS_VID) || ""; } catch {}
    if (!id) id = readCookie(COOKIE);
    if (!id) {
      id = "v" + Math.random().toString(36).slice(2) + Date.now().toString(36);
    }
    try { localStorage.setItem(LS_VID, id); } catch {}
    writeCookie(COOKIE, id);
    return id;
  }

  const vid = visitorId();
  let baseDwell = readStoredDwell();
  let pageDwellSec = 0;
  let visibleSince = document.hidden ? null : Date.now();
  let lastSentDwell = baseDwell;
  let formTouched = false;
  const hitVstrecha = PAGE_LANDING === "vstrecha";
  const PAGE_HIT_LANDINGS = {
    programma:1, komu:1, faq:1, offer:1, privacy:1, consent:1, vstrecha:1
  };
  const TRACK_SCROLL_KEYS = {
    problem: 1, invite: 1,
    stages: 1, format: 1, book: 1
  };
  const reachedSections = Object.create(null);
  let pendingSections = [];

  function pageLiveSec(){
    if (visibleSince == null) return 0;
    return Math.max(0, Math.floor((Date.now() - visibleSince) / 1000));
  }
  function activeDwell(){
    return baseDwell + pageDwellSec + pageLiveSec();
  }
  function flushToStorage(){
    if (visibleSince != null) {
      pageDwellSec += pageLiveSec();
      visibleSince = null;
    }
    baseDwell += pageDwellSec;
    pageDwellSec = 0;
    writeStoredDwell(baseDwell);
  }

  function send(extra){
    const sec = activeDwell();
    writeStoredDwell(sec);
    const payload = Object.assign({
      visitor_key: vid,
      dwell_sec: String(sec),
      hit_vstrecha: hitVstrecha ? "1" : "0",
      touched_form: formTouched ? "1" : "0",
      landing: PAGE_LANDING
    }, extra || {});
    if (PAGE_HIT_LANDINGS[PAGE_LANDING]) {
      payload["hit_" + PAGE_LANDING] = "1";
    }
    if (pendingSections.length) {
      payload.sections = pendingSections.join(",");
      pendingSections = [];
    }
    // x-www-form-urlencoded — стабильно на reg.ru (JSON body иногда теряется).
    const body = new URLSearchParams(payload).toString();
    try {
      fetch("/api/track.php", {
        method: "POST",
        headers: {"Content-Type": "application/x-www-form-urlencoded;charset=UTF-8"},
        body,
        keepalive: true,
        credentials: "same-origin"
      }).catch(() => {});
    } catch {}
  }

  // Наружу — чтобы форма заявки тоже пнула трек.
  window.__vsTrackTouchForm = function(){
    formTouched = true;
    send({touched_form: "1"});
  };

  function maybeSendDwell(force){
    const sec = activeDwell();
    writeStoredDwell(sec);
    const crossed10 = lastSentDwell < 10 && sec >= 10;
    const crossed60 = lastSentDwell < 60 && sec >= 60;
    if (!force && !crossed10 && !crossed60 && sec - lastSentDwell < 15) return;
    lastSentDwell = sec;
    send({dwell_sec: sec});
  }

  function markSection(key){
    if (!TRACK_SCROLL_KEYS[key] || reachedSections[key]) return;
    reachedSections[key] = true;
    pendingSections.push(key);
    send({sections: pendingSections.join(",")});
  }

  (function observeSections(){
    const list = Array.isArray(window.PAGE_SECTIONS) ? window.PAGE_SECTIONS : [];
    const targets = [];
    list.forEach(item => {
      const key = item && item.key;
      const id = item && item.id;
      if (!key || !TRACK_SCROLL_KEYS[key] || !id) return;
      const el = document.getElementById(id);
      if (el) targets.push({el, key});
    });
    if (!targets.length) return;
    if (!("IntersectionObserver" in window)) {
      targets.forEach(t => markSection(t.key));
      return;
    }
    // Высокие секции (напр. #stages) почти никогда не дают intersectionRatio ≥ 0.35.
    // Смотрим на «шапку» секции и засчитываем, когда она вошла в верхние ~65% экрана.
    const io = new IntersectionObserver(entries => {
      entries.forEach(e => {
        if (!e.isIntersecting) return;
        const hit = targets.find(t => t.probe === e.target || t.el === e.target);
        if (!hit) return;
        markSection(hit.key);
        io.unobserve(e.target);
      });
    }, { threshold: 0, rootMargin: "0px 0px -35% 0px" });
    targets.forEach(t => {
      const probe = t.el.querySelector(".kicker, h1, h2, .emotion") || t.el;
      t.probe = probe;
      io.observe(probe);
    });
  })();

  document.addEventListener("visibilitychange", () => {
    if (document.hidden) {
      flushToStorage();
      maybeSendDwell(true);
    } else {
      visibleSince = Date.now();
      baseDwell = readStoredDwell();
      pageDwellSec = 0;
    }
  });
  window.addEventListener("pagehide", () => {
    flushToStorage();
    maybeSendDwell(true);
  });

  send();
  setInterval(() => maybeSendDwell(false), 5000);

  function markFormTouch(){
    if (formTouched) return;
    formTouched = true;
    send({touched_form: 1});
  }
  document.querySelectorAll("form.js-lead-form").forEach(form => {
    form.addEventListener("pointerdown", markFormTouch, {passive: true, once: true});
    form.addEventListener("focusin", markFormTouch, {once: true});
  });
  } // end startTraffic

  runWhenAnalytics(startTraffic);
})();

(function interactions(){
  document.querySelectorAll(".stagger").forEach(group => {
    Array.prototype.forEach.call(group.children, (el, i) => el.style.setProperty("--i", i));
  });

  const canHover = window.matchMedia && window.matchMedia("(hover:hover)").matches;

  document.querySelectorAll(".flip").forEach(card => {
    function toggle(){
      const open = card.classList.toggle("is-open");
      card.setAttribute("aria-expanded", open ? "true" : "false");
    }
    card.addEventListener("click", () => { if (!canHover) toggle(); });
    card.addEventListener("keydown", e => {
      if (e.key === "Enter" || e.key === " ") {
        e.preventDefault();
        toggle();
      }
    });
  });

  document.querySelectorAll(".dcard").forEach(card => {
    const btn = card.querySelector(".dbtn");
    if (!btn) return;
    btn.addEventListener("click", () => {
      const open = card.classList.toggle("open");
      btn.setAttribute("aria-expanded", open ? "true" : "false");
      const label = btn.querySelector(".dtoggle");
      if (label && label.firstChild) label.firstChild.nodeValue = open ? "Свернуть" : "Подробнее";
    });
  });

  document.querySelectorAll(".word").forEach(chip => {
    chip.addEventListener("click", () => {
      const on = chip.classList.toggle("on");
      chip.setAttribute("aria-pressed", on ? "true" : "false");
    });
  });

  (function centerCertsSlider(){
    const row = document.querySelector(".certs-row");
    if (!row || !row.children.length) return;
    const mq = window.matchMedia("(max-width:720px)");
    let touched = false;

    function markTouched(){ touched = true; }

    function centerMiddle(){
      if (!mq.matches || touched) return;
      const items = row.children;
      const mid = items[Math.floor(items.length / 2)];
      if (!mid) return;
      const left = mid.offsetLeft - (row.clientWidth - mid.offsetWidth) / 2;
      row.scrollLeft = Math.max(0, left);
    }

    function onBreakpoint(e){
      if (e.matches) {
        touched = false;
        centerMiddle();
      }
    }

    row.addEventListener("pointerdown", markTouched, {passive: true});
    row.addEventListener("touchstart", markTouched, {passive: true});
    row.addEventListener("wheel", markTouched, {passive: true});
    centerMiddle();
    row.querySelectorAll("img").forEach(img => {
      if (!img.complete) img.addEventListener("load", centerMiddle, {once: true});
    });
    if (mq.addEventListener) mq.addEventListener("change", onBreakpoint);
    else if (mq.addListener) mq.addListener(onBreakpoint);
    window.addEventListener("load", centerMiddle, {once: true});
  })();
})();
