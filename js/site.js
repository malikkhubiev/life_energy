const YM = 114593555;
const BOT_USER = "teacher_life_bot";
// Прод: задайте window.LIFE_API = "https://ваш-vps-домен" до подключения этого файла.
const LIFE_API = (window.LIFE_API || "http://127.0.0.1:8000").replace(/\/$/, "");
let PRICE_RUBLES = 65000;

const SECTIONS = Array.isArray(window.PAGE_SECTIONS) ? window.PAGE_SECTIONS : [];
const PAGE_LANDING = window.PAGE_LANDING || "home";

function api(path){
  return LIFE_API ? LIFE_API + path : path;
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
    const payload = snapshot();
    const t = now();
    if (!force && t - lastSent < 2500) return;
    lastSent = t;
    const body = JSON.stringify(payload);
    const url = api("/api/behavior");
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

async function submitLeadForm(form){
  const name = (form.querySelector("[name=name]") || {}).value || "";
  const email = (form.querySelector("[name=email]") || {}).value || "";
  const phone = (form.querySelector("[name=phone]") || {}).value || "";
  const errEl = form.querySelector(".lead-error");
  const btn = form.querySelector("[type=submit]");
  function showErr(msg){
    if (errEl) { errEl.textContent = msg; errEl.hidden = false; }
  }
  if (errEl) errEl.hidden = true;
  if ((name || "").trim().length < 2) { showErr("Укажите имя"); return; }
  if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test((email || "").trim())) { showErr("Укажите почту"); return; }
  if (((phone || "").replace(/\D/g, "")).length < 10) { showErr("Укажите телефон"); return; }

  const utm = qsUtm();
  const cid = await getClientID();
  behavior.setCid(cid);
  const snap = behavior.snapshot();
  if (btn) { btn.disabled = true; btn.textContent = "Отправляем…"; }

  const testLead = isTestLead(name, email, phone);
  let botUrl = "https://t.me/" + BOT_USER;
  try {
    const r = await fetch(api("/api/leads"), {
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
      keepalive: true,
      mode: "cors"
    });
    const data = await r.json().catch(() => ({}));
    if (!r.ok) {
      // Ошибочная отправка: без цели Метрики и без markTelegramClick.
      showErr(data.detail || data.message || "Не удалось отправить. Попробуйте ещё раз.");
      if (btn) { btn.disabled = false; btn.textContent = "Записаться на встречу"; }
      return;
    }
    // Цель и воронка — только после успешного ответа API.
    behavior.markTelegramClick();
    if (!testLead) ymGoal("meeting_lead", 200);
    if (data.bot_url) botUrl = data.bot_url;
    else if (data.start) botUrl = "https://t.me/" + BOT_USER + "?start=" + encodeURIComponent(data.start);
  } catch {
    showErr("Нет связи с сервером. Проверьте интернет и попробуйте ещё раз.");
    if (btn) { btn.disabled = false; btn.textContent = "Записаться на встречу"; }
    return;
  }
  location.href = botUrl;
}

document.querySelectorAll("form.js-lead-form").forEach(form => {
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
  fetch(api("/api/dates"))
    .then(r => r.ok ? r.json() : null)
    .then(data => { if (data && data.ok) applyPrice(data); })
    .catch(() => {});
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
})();
