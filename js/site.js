const YM = 114593555;
const BOT_USER = "teacher_life_bot";
// VPS больше не нужен. LIFE_API задавайте только если сознательно шлёте behavior/dates на бэкенд.
const LIFE_API = String(window.LIFE_API || "").replace(/\/$/, "");
let PRICE_RUBLES = 65000;

const SECTIONS = Array.isArray(window.PAGE_SECTIONS) ? window.PAGE_SECTIONS : [];
const PAGE_LANDING = window.PAGE_LANDING || "home";

function api(path){
  if (!LIFE_API) return "";
  return LIFE_API + path;
}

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

function sessionId(){
  try {
    let id = sessionStorage.getItem("vs_sid");
    if (!id) {
      id = "s" + Math.random().toString(36).slice(2) + Date.now().toString(36);
      sessionStorage.setItem("vs_sid", id);
    }
    return id;
  } catch {
    return "s" + Date.now().toString(36);
  }
}

function isProdHost(){
  try {
    const h = (location.hostname || "").toLowerCase();
    return h === "malik-khubiev.ru" || h === "www.malik-khubiev.ru";
  } catch {
    return false;
  }
}

/** Тестовые/отладочные заявки не должны попадать в цели Метрики. */
function isTestLead(name, email, phone){
  const n = String(name || "").trim().toLowerCase();
  const e = String(email || "").trim().toLowerCase();
  const digits = String(phone || "").replace(/\D/g, "");
  if (!n && !e && !digits) return true;
  if (/(^|[^a-zа-яё])(test|тест|тестов|qwe|asdf)([^a-zа-яё]|$)/i.test(n)) return true;
  if (/@(test|example|localhost|invalid)(\.|$)/.test(e)) return true;
  if (/^(test|тест)([+._-]|@)/.test(e)) return true;
  if (/^(\d)\1{9,}$/.test(digits)) return true;
  if (/^7?0{10}$/.test(digits)) return true;
  try {
    const qs = new URLSearchParams(location.search);
    if (qs.get("noconvert") === "1" || qs.get("test") === "1") return true;
  } catch {}
  return false;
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
  });
}

const behavior = (function(){
  const sid = sessionId();
  const startedAt = Date.now();
  const state = {};
  SECTIONS.forEach(s => {
    state[s.key] = {reached: false, time_to_ms: null, dwell_ms: 0, _since: null};
  });
  // Виртуальные ключи: page_* и flip_*
  const extra = {};
  let clickedTelegram = false;
  let lastSent = 0;
  let metrikaCid = "";

  function ensureExtra(key, label){
    if (!extra[key]) extra[key] = {reached: false, time_to_ms: null, dwell_ms: 0, label: label || key};
    return extra[key];
  }

  function markExtra(key, label){
    const row = ensureExtra(key, label);
    if (!row.reached) {
      row.reached = true;
      row.time_to_ms = Math.max(0, Date.now() - startedAt);
      send(true);
    }
  }

  function now(){ return Date.now(); }

  function pauseAll(){
    const t = now();
    Object.values(state).forEach(row => {
      if (row._since != null) {
        row.dwell_ms += Math.max(0, t - row._since);
        row._since = null;
      }
    });
  }

  function enter(key){
    const row = state[key];
    if (!row) return;
    const t = now();
    if (!row.reached) {
      row.reached = true;
      row.time_to_ms = Math.max(0, t - startedAt);
    }
    if (row._since == null) row._since = t;
  }

  function leave(key){
    const row = state[key];
    if (!row || row._since == null) return;
    row.dwell_ms += Math.max(0, now() - row._since);
    row._since = null;
  }

  function snapshot(){
    const t = now();
    const sections = SECTIONS.map(s => {
      const row = state[s.key];
      const live = row._since != null ? Math.max(0, t - row._since) : 0;
      return {
        key: s.key,
        label: s.label,
        reached: row.reached ? 1 : 0,
        time_to_ms: row.time_to_ms,
        dwell_ms: Math.round(row.dwell_ms + live)
      };
    });
    Object.keys(extra).forEach(key => {
      const row = extra[key];
      sections.push({
        key,
        label: row.label,
        reached: row.reached ? 1 : 0,
        time_to_ms: row.time_to_ms,
        dwell_ms: Math.round(row.dwell_ms || 0)
      });
    });
    return {
      session_id: sid,
      metrika_client_id: metrikaCid,
      clicked_telegram: clickedTelegram ? 1 : 0,
      bot_started: 0,
      page_ms: Math.max(0, t - startedAt),
      landing_url: location.href,
      referrer: document.referrer || "",
      ...qsUtm(),
      sections
    };
  }

  function send(force){
    const url = api("/api/behavior");
    if (!url) return; // без VPS behavior не шлём — трафик идёт в /api/track.php
    const payload = snapshot();
    const t = now();
    if (!force && t - lastSent < 2500) return;
    lastSent = t;
    const body = JSON.stringify(payload);
    fetch(url, {
      method: "POST",
      headers: {"Content-Type": "application/json"},
      body,
      keepalive: true,
      mode: "cors"
    }).catch(() => {
      try {
        if (navigator.sendBeacon) {
          navigator.sendBeacon(url, new Blob([body], {type: "text/plain;charset=UTF-8"}));
        }
      } catch {}
    });
  }

  function markTelegramClick(){
    clickedTelegram = true;
    send(true);
  }

  function setCid(cid){ metrikaCid = cid || ""; }

  // Страница как секция воронки
  markExtra("page_" + PAGE_LANDING, "Страница: " + PAGE_LANDING);
  if (PAGE_LANDING === "vstrecha") {
    ymGoal("view_vstrecha", 20);
  }

  if ("IntersectionObserver" in window) {
    const io = new IntersectionObserver(entries => {
      let changed = false;
      entries.forEach(entry => {
        const key = entry.target.getAttribute("data-section");
        if (!key) return;
        if (entry.isIntersecting) {
          const before = state[key] && state[key].reached;
          enter(key);
          if (!before) changed = true;
        } else {
          leave(key);
        }
      });
      if (changed) send(true);
      else send(false);
    }, {threshold: [0, 0.05, 0.15, 0.35], rootMargin: "-8% 0px -18% 0px"});
    SECTIONS.forEach(s => {
      const el = document.getElementById(s.id);
      if (!el) return;
      el.setAttribute("data-section", s.key);
      io.observe(el);
    });
  } else {
    function checkScroll(){
      const vh = window.innerHeight || 800;
      SECTIONS.forEach(s => {
        const el = document.getElementById(s.id);
        if (!el) return;
        const r = el.getBoundingClientRect();
        if (r.top < vh * 0.75 && r.bottom > vh * 0.2) enter(s.key);
        else leave(s.key);
      });
      send(false);
    }
    window.addEventListener("scroll", checkScroll, {passive: true});
    checkScroll();
  }

  document.addEventListener("visibilitychange", () => {
    if (document.hidden) {
      pauseAll();
      send(true);
    }
  });
  window.addEventListener("pagehide", () => send(true));
  setInterval(() => send(false), 8000);
  setTimeout(() => send(true), 800);

  return {markTelegramClick, setCid, send, snapshot, sid, markExtra};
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
  const boxes = form.querySelectorAll(".lead-check input[type=checkbox]");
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
  const boxes = form.querySelectorAll(".lead-check input[type=checkbox]");
  boxes.forEach(box => {
    if (!box.checked) all = false;
  });
  form.classList.toggle("is-ready", all);
  return all;
}

async function submitLeadForm(form){
  const nameInput = form.querySelector("[name=name]");
  const emailInput = form.querySelector("[name=email]");
  const phoneInput = form.querySelector("[name=phone]");
  const name = (nameInput || {}).value || "";
  const email = (emailInput || {}).value || "";
  const phone = (phoneInput || {}).value || "";
  const errEl = form.querySelector(".lead-error");
  const btn = form.querySelector("[type=submit]");
  const btnLabel = "Хочу на встречу";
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

  const utm = qsUtm();
  const cid = await getClientID();
  behavior.setCid(cid);
  const snap = behavior.snapshot();
  if (btn) { btn.disabled = true; btn.textContent = "Отправляем…"; }

  try {
    // Same-origin PHP → MySQL. Без редиректа в Telegram.
    const r = await fetch("/api/submit.php", {
      method: "POST",
      headers: {"Content-Type": "application/json"},
      body: JSON.stringify({
        name: name.trim(),
        email: email.trim(),
        phone: phone.trim(),
        metrika_client_id: cid,
        session_id: behavior.sid,
        ...utm,
        landing_url: location.href,
        referrer: document.referrer,
        page_ms: snap.page_ms,
        sections: snap.sections
      }),
      keepalive: true
    });
    const data = await r.json().catch(() => ({}));
    if (!r.ok || data.ok === false) {
      showErr(data.message || data.detail || "Не удалось отправить. Попробуй ещё раз.");
      if (btn) { btn.disabled = false; btn.textContent = btnLabel; }
      return;
    }
  } catch {
    showErr("Нет связи с сервером. Проверь интернет и попробуй ещё раз.");
    if (btn) { btn.disabled = false; btn.textContent = btnLabel; }
    return;
  }

  // Сообщение вместо редиректа: скоро свяжемся и обсудим встречу.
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

  form.addEventListener("submit", e => {
    e.preventDefault();
    submitLeadForm(form);
  });
});

// Синхронизация цены с бэкендом
(function syncPrice(){
  function applyPrice(data){
    if (!data || !data.price_display) return;
    document.querySelectorAll(".js-price-text").forEach(el => {
      el.textContent = data.price_display;
    });
    document.querySelectorAll('meta[property="product:price:amount"]').forEach(el => {
      el.setAttribute("content", String(data.price_rubles));
    });
    PRICE_RUBLES = Number(data.price_rubles) || PRICE_RUBLES;
    try {
      const ld = document.querySelector('script[type="application/ld+json"]');
      if (ld && data.price_rubles != null) {
        const graph = JSON.parse(ld.textContent);
        const nodes = graph["@graph"] || (Array.isArray(graph) ? graph : [graph]);
        nodes.forEach(node => {
          const t = node["@type"];
          const isProduct = t === "Product" || (Array.isArray(t) && t.indexOf("Product") !== -1);
          if (isProduct && node.offers) node.offers.price = String(data.price_rubles);
        });
        ld.textContent = JSON.stringify(graph);
      }
    } catch {}
  }
  const datesUrl = api("/api/dates");
  if (datesUrl) {
    fetch(datesUrl)
      .then(r => r.ok ? r.json() : null)
      .then(data => { if (data && data.ok) applyPrice(data); })
      .catch(() => {});
  }
})();

document.addEventListener("yacounter" + YM + "inited", async () => {
  const utm = qsUtm();
  const cid = await getClientID();
  behavior.setCid(cid);
  ym(YM, "userParams", {
    landing: PAGE_LANDING,
    has_yclid: utm.yclid ? "1" : "0",
    utm_source: utm.utm_source || "",
    utm_campaign: utm.utm_campaign || "",
    utm_content: utm.utm_content || "",
    utm_term: utm.utm_term || ""
  });
  behavior.send(true);
});

(function revealOnScroll(){
  const nodes = document.querySelectorAll(".reveal, .stagger");
  if (!nodes.length) return;
  const show = n => n.classList.add("in");
  if (!("IntersectionObserver" in window)) {
    nodes.forEach(show);
    return;
  }
  // threshold 0: высокий блок (роадмап) иначе может никогда не набрать 12% высоты экрана
  const io = new IntersectionObserver(entries => {
    entries.forEach(e => {
      if (!e.isIntersecting) return;
      show(e.target);
      io.unobserve(e.target);
    });
  }, {threshold: 0, rootMargin: "0px 0px -6% 0px"});
  nodes.forEach(n => io.observe(n));
  // страховка: если IO не сработал (кэш/старый WebView) — показать через секунду
  setTimeout(() => {
    nodes.forEach(n => { if (!n.classList.contains("in")) show(n); });
  }, 1200);
})();

/** Уникальные визиты: cookie + localStorage → /api/track.php
 *  Время на сайте суммируется между страницами через localStorage. */
(function siteTraffic(){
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
  // Уже накопленное время с прошлых страниц сайта.
  let baseDwell = readStoredDwell();
  let pageDwellSec = 0;
  let visibleSince = document.hidden ? null : Date.now();
  let lastSentDwell = baseDwell;
  let formTouched = false;
  const hitVstrecha = PAGE_LANDING === "vstrecha";

  function pageLiveSec(){
    if (visibleSince == null) return 0;
    return Math.max(0, Math.floor((Date.now() - visibleSince) / 1000));
  }
  function activeDwell(){
    return baseDwell + pageDwellSec + pageLiveSec();
  }
  /** Закрыть текущий тик видимости и сохранить сумму в localStorage. */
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
    writeStoredDwell(sec); // на лету тоже пишем, чтобы переход не потерял секунды
    const payload = Object.assign({
      visitor_key: vid,
      dwell_sec: sec,
      hit_vstrecha: hitVstrecha ? 1 : 0,
      touched_form: formTouched ? 1 : 0,
      landing: PAGE_LANDING
    }, extra || {});
    const body = JSON.stringify(payload);
    try {
      if (navigator.sendBeacon) {
        navigator.sendBeacon("/api/track.php", new Blob([body], {type: "application/json"}));
        return;
      }
    } catch {}
    try {
      fetch("/api/track.php", {
        method: "POST",
        headers: {"Content-Type": "application/json"},
        body,
        keepalive: true
      }).catch(() => {});
    } catch {}
  }

  function maybeSendDwell(force){
    const sec = activeDwell();
    writeStoredDwell(sec);
    const crossed10 = lastSentDwell < 10 && sec >= 10;
    const crossed60 = lastSentDwell < 60 && sec >= 60;
    if (!force && !crossed10 && !crossed60 && sec - lastSentDwell < 15) return;
    lastSentDwell = sec;
    send({dwell_sec: sec});
  }

  document.addEventListener("visibilitychange", () => {
    if (document.hidden) {
      flushToStorage();
      maybeSendDwell(true);
    } else {
      visibleSince = Date.now();
      baseDwell = readStoredDwell(); // на случай другой вкладки
      pageDwellSec = 0;
    }
  });
  window.addEventListener("pagehide", () => {
    flushToStorage();
    maybeSendDwell(true);
  });

  send(); // первый ping с уже накопленным временем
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
})();

(function interactions(){
  document.querySelectorAll(".stagger").forEach(group => {
    Array.prototype.forEach.call(group.children, (el, i) => el.style.setProperty("--i", i));
  });

  const canHover = window.matchMedia && window.matchMedia("(hover:hover)").matches;

  document.querySelectorAll(".flip").forEach((card, idx) => {
    const cap = card.querySelector(".flip-cap b");
    const label = (cap && cap.textContent) || ("Карточка " + (idx + 1));
    const key = "flip_" + (idx + 1);

    function track(){
      behavior.markExtra(key, "Flip: " + label);
    }
    function toggle(){
      const open = card.classList.toggle("is-open");
      card.setAttribute("aria-expanded", open ? "true" : "false");
      if (open) track();
    }
    card.addEventListener("mouseenter", track);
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

  /* Мобильный слайдер сертификатов: стартуем с центральной карточки */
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
