(function () {
  function qs(params) {
    const esc = encodeURIComponent;
    return Object.keys(params)
      .filter((k) => params[k] !== "" && params[k] !== null && typeof params[k] !== "undefined")
      .map((k) => esc(k) + "=" + esc(params[k]))
      .join("&");
  }

  function el(root, sel) {
    return root.querySelector(sel);
  }

  function setText(root, sel, text) {
    const node = el(root, sel);
    if (node) node.textContent = text || "";
  }

  function uniq(arr) {
    return Array.from(new Set(arr));
  }

  function normalizeStr(s) {
    return (s || "").toString().trim();
  }

  function toNum(x) {
    const n = parseFloat(x);
    return Number.isFinite(n) ? n : null;
  }

  function escHtml(str) {
    return (str ?? "")
      .toString()
      .replaceAll("&", "&amp;")
      .replaceAll("<", "&lt;")
      .replaceAll(">", "&gt;")
      .replaceAll('"', "&quot;")
      .replaceAll("'", "&#039;");
  }

  function cssEscape(v) {
    const s = (v ?? "").toString();
    if (window.CSS && typeof CSS.escape === "function") return CSS.escape(s);
    // fallback simple
    return s.replace(/["\\]/g, "\\$&");
  }

  function slugToUrlParam(slug) {
    // source_slug: la_molina -> url: la-molina
    return normalizeStr(slug).replace(/_/g, "-");
  }

  function urlParamToSlug(param) {
    // url: la-molina -> source_slug: la_molina
    return normalizeStr(param).replace(/-/g, "_");
  }

  function addOrReplaceQueryParam(url, key, value) {
    const u = (url || "").toString();
    if (!u) return "#";
    try {
      const parsed = new URL(u, window.location.href);
      parsed.searchParams.set(key, value);
      return parsed.toString();
    } catch (e) {
      // fallback básico
      const sep = u.includes("?") ? "&" : "?";
      return u + sep + encodeURIComponent(key) + "=" + encodeURIComponent(value);
    }
  }

  function initUI(cfg) {
    const root = document.getElementById(cfg.uiId);
    if (!root) return;

    if (!window.L) {
      setText(root, ".fwe-ui-status", "Leaflet no cargó (script/CSS).");
      return;
    }

    const qInput = el(root, ".fwe-ui-q");
    const countrySel = el(root, ".fwe-ui-country");
    const regionSel = el(root, ".fwe-ui-region");
    const applyBtn = el(root, ".fwe-ui-apply");
    const resetBtn = el(root, ".fwe-ui-reset");
    const mapWrap = el(root, ".fwe-ui-map");
    const listWrap = el(root, ".fwe-ui-list");
    const sortSel = el(root, ".fwe-ui-sort");
    
    let sortMode = "top";
    if (sortSel && sortSel.value) sortMode = sortSel.value;

    setText(root, ".fwe-ui-status", "Cargando...");
    setText(root, ".fwe-ui-count", "");

    // ---- MAPA BASE
    let map;
    try {
      map = L.map(mapWrap).setView([40.4168, -3.7038], cfg.zoom || 6);
    } catch (e) {
      setText(root, ".fwe-ui-status", "Error inicializando el mapa.");
      console.error("Leaflet init error:", e);
      return;
    }

    L.tileLayer("https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png", {
      maxZoom: 19,
      attribution: "&copy; OpenStreetMap",
    }).addTo(map);

    // Cluster si está disponible
    const markersLayer = (L.markerClusterGroup ? L.markerClusterGroup() : L.layerGroup()).addTo(map);

    function clearMarkers() {
      markersLayer.clearLayers();
    }

    // ---- FORECAST WRAP
    let forecastWrap = el(root, ".fwe-ui-forecast");
    if (!forecastWrap) {
      forecastWrap = document.createElement("div");
      forecastWrap.className = "fwe-ui-forecast";
      root.insertBefore(forecastWrap, listWrap);
    }

    // -----------------------
    // URL sync (sin recargar)
    // -----------------------
    function setUrlSelectedCenter(sourceSlug) {
      try {
        const slug = normalizeStr(sourceSlug);
        if (!slug) return;
        const url = new URL(window.location.href);
        url.searchParams.set("ski_center", slugToUrlParam(slug));
        window.history.replaceState({}, "", url.toString());
      } catch (e) {}
    }

    // -----------------------
    // UX: scroll al forecast grande
    // -----------------------
    function scrollToForecast() {
      try {
        if (!forecastWrap) return;
        forecastWrap.scrollIntoView({ behavior: "smooth", block: "start" });
      } catch (e) {}
    }

    // -----------------------
    // UX: flash de card activa
    // -----------------------
    function flashActiveCard(cardEl) {
      if (!cardEl) return;
      cardEl.classList.remove("fwe-flash");
      // fuerza reflow
      void cardEl.offsetWidth;
      cardEl.classList.add("fwe-flash");
    }

    // -----------------------
    // Forecast cache (MEM) + in-flight
    // -----------------------
    const forecastCache = new Map(); // slug -> { ts, json }
    const forecastInFlight = new Map(); // slug -> Promise<json>
    const FORECAST_TTL_MS = 10 * 60 * 1000; // 10 min

    function getCachedForecast(slug) {
      const key = normalizeStr(slug);
      if (!key) return null;
      const hit = forecastCache.get(key);
      if (!hit) return null;
      if (Date.now() - hit.ts > FORECAST_TTL_MS) {
        forecastCache.delete(key);
        return null;
      }
      return hit.json;
    }

    function setCachedForecast(slug, json) {
      const key = normalizeStr(slug);
      if (!key) return;
      forecastCache.set(key, { ts: Date.now(), json });
    }

    // Estado forecast grande
    const FORECAST_LIMIT = 5;
    const forecastState = {
      slug: null,
      expanded: false,
      raw: null,
      reqId: 0, // para ignorar respuestas viejas
    };

    function forecastUrlForSlug(slug) {
      slug = normalizeStr(slug);
      if (!slug) return "";
      if (cfg.forecastUrl && typeof cfg.forecastUrl === "string") {
        return cfg.forecastUrl.replace("{slug}", encodeURIComponent(slug));
      }
      try {
        var u = new URL(cfg.restUrl, window.location.href);
        u.pathname = u.pathname.replace(/\/centers\/?$/, "/forecast/" + encodeURIComponent(slug));
        u.search = "";
        return u.toString();
      } catch (e) {
        return window.location.origin + "/wp-json/freshwind/v1/forecast/" + encodeURIComponent(slug);
      }
    }

    function forecastUrlAltForSlug(slug) {
      slug = normalizeStr(slug);
      if (!slug || !cfg.forecastUrlAlt) return null;
      return cfg.forecastUrlAlt.replace("{slug}", encodeURIComponent(slug));
    }

    function wmoLabel(code) {
      if (code === null || typeof code === "undefined") return "Meteo";
      const c = Number(code);
      if (!Number.isFinite(c)) return "Meteo";
      if (c === 0) return "Despejado";
      if ([1, 2, 3].includes(c)) return "Nubes";
      if ([45, 48].includes(c)) return "Niebla";
      if ([51, 53, 55, 56, 57, 61, 63, 65, 66, 67, 80, 81, 82].includes(c)) return "Lluvia";
      if ([71, 73, 75, 77, 85, 86].includes(c)) return "Nieve";
      if ([95, 96, 99].includes(c)) return "Tormenta";
      return "Meteo";
    }

    function wmoIconSvg(code) {
      const c = Number(code);
      const svg = (path) =>
        `<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false">
          <path fill="currentColor" d="${path}"></path>
        </svg>`;

      if (c === 0) {
        return svg(
          "M12 18a6 6 0 1 1 0-12 6 6 0 0 1 0 12Zm0-16h1v3h-1V2Zm0 17h1v3h-1v-3ZM2 11h3v1H2v-1Zm17 0h3v1h-3v-1ZM4.2 4.9l.7-.7 2.1 2.1-.7.7L4.2 4.9Zm12.9 12.9l.7-.7 2.1 2.1-.7.7-2.1-2.1ZM19.8 4.9l-2.1 2.1-.7-.7 2.1-2.1.7.7ZM6.9 17.8l-2.1 2.1-.7-.7 2.1-2.1.7.7Z"
        );
      }

      if ([1, 2, 3].includes(c)) {
        return svg(
          "M7 18h10a4 4 0 0 0 .2-8 5.5 5.5 0 0 0-10.6 1.5A3.5 3.5 0 0 0 7 18Zm0-2a1.5 1.5 0 0 1 0-3h.3l.2-1A3.5 3.5 0 0 1 14.4 11l.2 1H17a2 2 0 0 1 0 4H7Z"
        );
      }

      if ([45, 48].includes(c)) {
        return svg("M4 10h16v1H4v-1Zm2 3h12v1H6v-1Zm-1 3h14v1H5v-1Z");
      }

      if ([51, 53, 55, 56, 57, 61, 63, 65, 66, 67, 80, 81, 82].includes(c)) {
        return svg(
          "M7 17h10a4 4 0 0 0 .2-8 5.5 5.5 0 0 0-10.6 1.5A3.5 3.5 0 0 0 7 17Zm2 2 1 2-1 .5-1-2 1-.5Zm4 0 1 2-1 .5-1-2 1-.5Zm4 0 1 2-1 .5-1-2 1-.5Z"
        );
      }

      if ([71, 73, 75, 77, 85, 86].includes(c)) {
        return svg(
          "M7 17h10a4 4 0 0 0 .2-8 5.5 5.5 0 0 0-10.6 1.5A3.5 3.5 0 0 0 7 17Zm1.5 2.5 1-1 1 1-1 1-1-1Zm5 0 1-1 1 1-1 1-1-1Zm-2.5 2 1-1 1 1-1 1-1-1Z"
        );
      }

      if ([95, 96, 99].includes(c)) {
        return svg(
          "M7 17h10a4 4 0 0 0 .2-8 5.5 5.5 0 0 0-10.6 1.5A3.5 3.5 0 0 0 7 17Zm4 2 2-3h-2l2-3h-1l-2 3h2l-2 3h1Z"
        );
      }

      return svg("M12 18a6 6 0 1 1 0-12 6 6 0 0 1 0 12Z");
    }

    function enableDragScrollX(container) {
      if (!container || container.__dragBound) return;
      container.__dragBound = true;

      let isDown = false;
      let startX = 0;
      let startScrollLeft = 0;
      let moved = false;

      const onDown = (clientX) => {
        isDown = true;
        moved = false;
        startX = clientX;
        startScrollLeft = container.scrollLeft;
        container.classList.add("is-dragging");
      };

      const onMove = (clientX) => {
        if (!isDown) return;
        const dx = clientX - startX;
        if (Math.abs(dx) > 3) moved = true;
        container.scrollLeft = startScrollLeft - dx;
      };

      const onUp = () => {
        isDown = false;
        container.classList.remove("is-dragging");
        if (moved) setTimeout(() => (moved = false), 0);
      };

      // Mouse
      container.addEventListener("mousedown", (e) => onDown(e.clientX));
      window.addEventListener("mousemove", (e) => onMove(e.clientX));
      window.addEventListener("mouseup", onUp);

      // Touch
      container.addEventListener("touchstart", (e) => onDown(e.touches[0].clientX), { passive: true });
      container.addEventListener("touchmove", (e) => onMove(e.touches[0].clientX), { passive: true });
      container.addEventListener("touchend", onUp, { passive: true });
    }

    function pickForecastSummary(resp) {
      const data = resp && resp.data ? resp.data : null;
      if (!data) return null;

      const current = data.current || {};
      const daily = data.daily || {};
      const dailyUnits = data.daily_units || {};
      const currentUnits = data.current_units || {};

      const temp = toNum(current.temperature_2m);
      const wind = toNum(current.wind_speed_10m);
      const gust = toNum(current.wind_gusts_10m);
      const code = toNum(current.weather_code);

      let snow = null;
      if (Array.isArray(daily.snowfall_sum) && daily.snowfall_sum.length) snow = toNum(daily.snowfall_sum[0]);

      return {
        temp,
        wind,
        gust,
        code,
        snow,
        tempUnit: currentUnits.temperature_2m || "°C",
        windUnit: currentUnits.wind_speed_10m || "km/h",
        snowUnit: dailyUnits.snowfall_sum || "cm",
      };
    }

    function forecastBadge(summary) {
      if (!summary) return { text: "Sin datos", cls: "is-muted" };
      if (summary.wind !== null && summary.wind >= 35) return { text: "Viento fuerte", cls: "is-windy" };
      if (summary.snow !== null && summary.snow >= 5) return { text: "Nieve", cls: "is-snowy" };
      return { text: "OK", cls: "is-ok" };
    }
    
    
    function buildBadges(summary) {
      const out = [];
      if (!summary) return out;
    
      // Ajusta umbrales si quieres (estos son razonables)
      if (summary.wind != null && summary.wind <= 25) out.push({ cls: "is-ok", text: "Viento OK" });
      if (summary.snow != null && summary.snow >= 5) out.push({ cls: "is-snowy", text: "Nieve OK" });
      if (summary.temp != null && summary.temp >= -8 && summary.temp <= 2) out.push({ cls: "is-ok", text: "Temp OK" });
    
      return out.slice(0, 3);
    }


    function renderForecastEmptyBig(msg) {
      forecastWrap.innerHTML = `
        <div class="fwe-forecast fwe-forecast-big">
          <div class="fwe-forecast-title">${escHtml(msg || "Selecciona un centro para ver el forecast")}</div>
        </div>
      `;
    }

    // -----------------------
    // Ranking (Ski Score)
    // -----------------------
    const centerBySlug = new Map(); // slug -> center object
    const scoreBySlug = new Map(); // slug -> number
    const summaryBySlug = new Map(); // slug -> summary
    let reorderTimer = null;

    function clamp(n, a, b) {
      return Math.max(a, Math.min(b, n));
    }

    function computeSkiScore(summary) {
      if (!summary) return 0;

      const snow = summary.snow ?? 0;
      const wind = summary.wind ?? 0;
      const gust = summary.gust ?? wind ?? 0;
      const temp = summary.temp;

      const snowPts = clamp(snow, 0, 40) * 4; // 0..160
      const windPenalty = clamp(wind - 15, 0, 40) * 3; // 0..120
      const gustPenalty = clamp(gust - 25, 0, 60) * 2; // 0..120

      let tempPenalty = 0;
      if (typeof temp === "number" && Number.isFinite(temp)) {
        const ideal = -3;
        tempPenalty = clamp(Math.abs(temp - ideal), 0, 20) * 3; // 0..60
      }

      const score = snowPts - windPenalty - gustPenalty - tempPenalty;
      return clamp(Math.round(score), 0, 100);
    }

    function getTopSlugs(n = 3) {
      const entries = Array.from(scoreBySlug.entries());
      entries.sort((a, b) => (b[1] ?? 0) - (a[1] ?? 0));
      return entries.slice(0, n).map(([slug]) => slug);
    }

    function ensureTopWrap() {
      let topWrap = el(root, ".fwe-ui-top");
      if (!topWrap) {
        topWrap = document.createElement("div");
        topWrap.className = "fwe-ui-top";
        root.insertBefore(topWrap, listWrap);
      }
      return topWrap;
    }

    function renderTopPicks() {
      const topWrap = ensureTopWrap();
      const top = getTopSlugs(3).filter(Boolean);

      if (!top.length) {
        topWrap.innerHTML = "";
        return;
      }

      const cards = top
        .map((slug, idx) => {
          const c = centerBySlug.get(slug);
          if (!c) return "";

          const title = escHtml(c.title || slug);
          const meta = escHtml([c.country, c.region].filter(Boolean).join(" · "));
          const tz = c.timezone ? ` · ${escHtml(c.timezone)}` : "";

          const base = c.permalink ? String(c.permalink) : "#";
          const linkUrl = base ? addOrReplaceQueryParam(base, "ski_center", slugToUrlParam(slug)) : "#";

          
          const rankLabel = idx === 0 ? "🔥 #1" : idx === 1 ? "✨ #2" : "⭐ #3";

          return `
            <div class="fwe-top-card" role="button" tabindex="0" data-slug="${escHtml(slug)}">
              <div class="fwe-top-card-head">
                <span class="fwe-top-rank">${rankLabel}</span>
              </div>
              <div class="fwe-top-title">${title}</div>
              <div class="fwe-top-meta">${meta}${tz}</div>
              <div class="fwe-top-actions">
                <a href="${escHtml(linkUrl)}">Ver centro</a>
              </div>
            </div>
          `;
        })
        .join("");

      topWrap.innerHTML = `
        <div class="fwe-top">
          <div class="fwe-top-title">Top hoy (Ski)</div>
          <div class="fwe-top-grid">${cards}</div>
        </div>
      `;

      topWrap.querySelectorAll(".fwe-top-card[data-slug]").forEach((node) => {
        const slug = node.getAttribute("data-slug");
        node.addEventListener("click", (e) => {
          if (e.target && e.target.closest("a")) return;
          focusCenterBySlug(slug);
        });
        node.addEventListener("keydown", (e) => {
          if (e.key === "Enter" || e.key === " ") {
            if (document.activeElement && document.activeElement.closest("a")) return;
            e.preventDefault();
            focusCenterBySlug(slug);
          }
        });
      });
    }
    
    function sortCardsInDom() {
      const grid = listWrap.querySelector(".fwe-cards");
      if (!grid) return;
    
      const cards = Array.from(grid.querySelectorAll(".fwe-card[data-slug]"));
      if (!cards.length) return;
    
      const getSummary = (slug) => summaryBySlug.get(slug) || null;
      const getScore = (slug) => scoreBySlug.get(slug) ?? -1;
    
      cards.sort((a, b) => {
        const sa = normalizeStr(a.getAttribute("data-slug"));
        const sb = normalizeStr(b.getAttribute("data-slug"));
    
        if (sortMode === "az") {
          const ta = normalizeStr((centerBySlug.get(sa) && centerBySlug.get(sa).title) || sa);
          const tb = normalizeStr((centerBySlug.get(sb) && centerBySlug.get(sb).title) || sb);
          return ta.localeCompare(tb);
        }
    
        if (sortMode === "snow") {
          const aa = (getSummary(sa) && getSummary(sa).snow) ?? -999;
          const bb = (getSummary(sb) && getSummary(sb).snow) ?? -999;
          return (bb - aa) || (getScore(sb) - getScore(sa));
        }
    
        if (sortMode === "wind") {
          const aa = (getSummary(sa) && getSummary(sa).wind) ?? 9999;
          const bb = (getSummary(sb) && getSummary(sb).wind) ?? 9999;
          return (aa - bb) || (getScore(sb) - getScore(sa));
        }
    
        if (sortMode === "temp") {
          const ideal = -3;
          const aa = getSummary(sa) && typeof getSummary(sa).temp === "number" ? getSummary(sa).temp : null;
          const bb = getSummary(sb) && typeof getSummary(sb).temp === "number" ? getSummary(sb).temp : null;
          const da = aa === null ? 9999 : Math.abs(aa - ideal);
          const db = bb === null ? 9999 : Math.abs(bb - ideal);
          return (da - db) || (getScore(sb) - getScore(sa));
        }
    
        // top (default)
        return getScore(sb) - getScore(sa);
      });
    
      cards.forEach((c) => grid.appendChild(c));
    }

    
        
    function scheduleReorderList() {
      if (reorderTimer) return;
      reorderTimer = setTimeout(() => {
        reorderTimer = null;
        sortCardsInDom();
      }, 120);
    }


    function renderForecastBig(resp) {
      const centerTitle =
        (resp && resp.center && resp.center.title) ||
        (forecastState.slug ? forecastState.slug : "Centro");

      const data = resp && resp.data ? resp.data : null;
      const daily = data && data.daily ? data.daily : null;

      if (!daily || !Array.isArray(daily.time) || daily.time.length === 0) {
        renderForecastEmptyBig("No hay datos de forecast");
        return;
      }

      const summary = pickForecastSummary(resp);
      const badge = forecastBadge(summary);

      const tTxt = summary && summary.temp !== null ? `${summary.temp.toFixed(1)}${summary.tempUnit}` : "—";
      const wTxt = summary && summary.wind !== null ? `${Math.round(summary.wind)} ${summary.windUnit}` : "—";
      const gTxt = summary && summary.gust !== null ? `${Math.round(summary.gust)} ${summary.windUnit}` : null;
      const sTxt = summary && summary.snow !== null ? `${summary.snow.toFixed(1)} ${summary.snowUnit}` : "0";

      const times = daily.time || [];
      const tminArr = daily.temperature_2m_min || [];
      const tmaxArr = daily.temperature_2m_max || [];
      const snowArr = daily.snowfall_sum || [];
      const windMaxArr = daily.wind_speed_10m_max || [];
      const codeArr = daily.weather_code || [];

      const totalDays = times.length;
      const showAll = !!forecastState.expanded;
      const maxDays = showAll ? totalDays : Math.min(FORECAST_LIMIT, totalDays);

      let rowsHtml = "";
      for (let i = 0; i < maxDays; i++) {
        const day = times[i];
        const minV = toNum(tminArr[i]);
        const maxV = toNum(tmaxArr[i]);
        const snowV = toNum(snowArr[i]);
        const windV = toNum(windMaxArr[i]);
        const dayCode = Array.isArray(codeArr) && typeof codeArr[i] !== "undefined" ? codeArr[i] : null;

        rowsHtml += `
          <div class="fwe-forecast-day">
            <div class="fwe-forecast-date">
              <span class="fwe-forecast-icon">${wmoIconSvg(dayCode)}</span>
              <span>${escHtml(day)}</span>
            </div>
            <div class="fwe-forecast-row">Temp ${minV !== null ? Math.round(minV) : "—"}° / ${maxV !== null ? Math.round(maxV) : "—"}°</div>
            <div class="fwe-forecast-row">Nieve ${snowV !== null ? snowV.toFixed(1) : "—"} cm</div>
            <div class="fwe-forecast-row">Viento ${windV !== null ? Math.round(windV) : "—"} km/h</div>
          </div>
        `;
      }

      const canToggle = totalDays > FORECAST_LIMIT;
      const toggleText = showAll ? "Ver menos" : "Ver 14 días";

      const slug = normalizeStr(forecastState.slug || "");
      const centerPermalinkRaw = resp && resp.center && resp.center.permalink ? String(resp.center.permalink) : "#";
      const centerPermalink = addOrReplaceQueryParam(centerPermalinkRaw, "ski_center", slugToUrlParam(slug));

      forecastWrap.innerHTML = `
        <div class="fwe-forecast fwe-forecast-big">
          <div class="fwe-forecast-title">Forecast · ${escHtml(centerTitle)}</div>

          <div class="fwe-forecast-actions">
            <a class="fwe-forecast-link" href="${escHtml(centerPermalink)}">Ver centro seleccionado</a>
          </div>

          <div class="fwe-forecast-summary">
            <span class="fwe-forecast-badge ${badge.cls}">${escHtml(badge.text)}</span>
            <span class="fwe-forecast-label">${escHtml(wmoLabel(summary ? summary.code : null))}</span>
            <span class="fwe-forecast-metric">🌡️ ${escHtml(tTxt)}</span>
            <span class="fwe-forecast-metric">💨 ${escHtml(wTxt)}${gTxt ? ` (rachas ${escHtml(gTxt)})` : ""}</span>
            <span class="fwe-forecast-metric">❄️ ${escHtml(sTxt)}</span>
          </div>

          <div class="fwe-forecast-days">${rowsHtml}</div>

          ${
            canToggle
              ? `<button type="button" class="fwe-forecast-toggle" data-toggle="1">${escHtml(toggleText)}</button>`
              : ""
          }
        </div>
      `;

      const daysEl = forecastWrap.querySelector(".fwe-forecast-days");
      if (daysEl) {
        try {
          daysEl.scrollTo({ left: 0, behavior: "smooth" });
        } catch (e) {
          daysEl.scrollLeft = 0;
        }
        enableDragScrollX(daysEl);
      }

      const toggleBtn = forecastWrap.querySelector(".fwe-forecast-toggle[data-toggle='1']");
      if (toggleBtn) {
        toggleBtn.addEventListener("click", () => {
          forecastState.expanded = !forecastState.expanded;
          renderForecastBig(forecastState.raw);
        });
      }
    }

    // ---- MINI FORECAST EN CADA CARD
    function renderMiniForecastIntoCard(slug, resp) {
      slug = normalizeStr(slug);
      if (!slug) return;

      const node = root.querySelector(`.fwe-card-forecast[data-slug="${cssEscape(slug)}"]`);
      if (!node) return;

      const summary = pickForecastSummary(resp);
      if (!summary) {
        node.innerHTML = `<span class="fwe-forecast-error">Sin meteo</span>`;
        return;
      }

      const badge = forecastBadge(summary);
      const label = wmoLabel(summary.code);
      
      const chips = buildBadges(summary);
        const chipsHtml = chips.length
          ? `<div class="fwe-card-badges">${chips
              .map((b) => `<span class="fwe-chip ${escHtml(b.cls)}">${escHtml(b.text)}</span>`)
              .join("")}</div>`
          : "";


      const t = summary.temp !== null ? `${summary.temp.toFixed(1)}${summary.tempUnit}` : "—";
      const w = summary.wind !== null ? `${Math.round(summary.wind)} ${summary.windUnit}` : "—";
      const g = summary.gust !== null ? `${Math.round(summary.gust)} ${summary.windUnit}` : null;
      const sn = summary.snow !== null ? `${summary.snow.toFixed(1)} ${summary.snowUnit}` : "0";

      node.innerHTML = `
        <div class="fwe-forecast-row">
          <span class="fwe-forecast-badge ${badge.cls}">${escHtml(badge.text)}</span>
          <span class="fwe-forecast-label">${escHtml(label)}</span>
        </div>
          ${chipsHtml}
        <div class="fwe-forecast-metrics">
          <span>🌡️ ${escHtml(t)}</span>
          <span>💨 ${escHtml(w)}${g ? ` (rachas ${escHtml(g)})` : ""}</span>
          <span>❄️ ${escHtml(sn)}</span>
        </div>
      `;

      // --- ranking ---
      summaryBySlug.set(slug, summary);
      const score = computeSkiScore(summary);
      scoreBySlug.set(slug, score);

     

      renderTopPicks();
      scheduleReorderList();
    }

    // ---- FETCH forecast (shared) con cache + in-flight
    async function fetchForecast(slug) {
      slug = normalizeStr(slug);
      if (!slug) throw new Error("Missing slug");

      var cached = getCachedForecast(slug);
      if (cached) return cached;

      if (forecastInFlight.has(slug)) {
        return forecastInFlight.get(slug);
      }

      var p = (async () => {
        var url = forecastUrlForSlug(slug) + "?" + qs({ force: 0 });
        var urlAlt = forecastUrlAltForSlug(slug);
        if (urlAlt) urlAlt = urlAlt + "&" + qs({ force: 0 });
        var json = await fetchJSON(url, urlAlt);
        setCachedForecast(slug, json);
        return json;
      })();

      forecastInFlight.set(slug, p);

      try {
        return await p;
      } finally {
        forecastInFlight.delete(slug);
      }
    }

    function runPool(items, worker, concurrency) {
      let i = 0;
      const results = [];
      const runners = new Array(Math.max(1, concurrency)).fill(0).map(async () => {
        while (i < items.length) {
          const idx = i++;
          try {
            results[idx] = await worker(items[idx]);
          } catch (e) {
            results[idx] = null;
          }
        }
      });
      return Promise.all(runners).then(() => results);
    }

    function loadMiniForecastForItems(items) {
      const slugs = (items || [])
        .map((c) => normalizeStr(c.source_slug || ""))
        .filter(Boolean);

      const unique = Array.from(new Set(slugs));

      runPool(
        unique,
        async (slug) => {
          try {
            const json = await fetchForecast(slug);
            renderMiniForecastIntoCard(slug, json);
            return true;
          } catch (e) {
            renderMiniForecastIntoCard(slug, null);
            return false;
          }
        },
        3
      );
    }

    // ---- SELECCION (card / marker) + forecast grande
    let markersBySlug = {};
    let activeSlug = null;

    function setActiveCard(slug) {
      slug = normalizeStr(slug);
      if (!slug) return;

      let newCard = null;

      if (activeSlug) {
        const prev = listWrap.querySelector(`.fwe-card[data-slug="${cssEscape(activeSlug)}"]`);
        if (prev) prev.classList.remove("is-active");
      }

      activeSlug = slug;
      const card = listWrap.querySelector(`.fwe-card[data-slug="${cssEscape(slug)}"]`);
      if (card) {
        card.classList.add("is-active");
        newCard = card;
      }

      // feedback pro
      flashActiveCard(newCard);
    }

    async function loadForecastBigForSlug(slug) {
      slug = normalizeStr(slug);
      if (!slug) return;

      // reqId para ignorar respuestas viejas
      const reqId = ++forecastState.reqId;

      if (forecastState.slug === slug && forecastState.raw) {
        renderForecastBig(forecastState.raw);
        return;
      }

      forecastState.slug = slug;
      forecastState.expanded = false;
      forecastState.raw = null;

      forecastWrap.innerHTML = `
        <div class="fwe-forecast fwe-forecast-big">
          <div class="fwe-forecast-title">Cargando forecast...</div>
        </div>
      `;

      try {
        const json = await fetchForecast(slug);

        // si el usuario cambió de centro en medio, ignoramos
        if (reqId !== forecastState.reqId) return;

        forecastState.raw = json;
        renderForecastBig(json);
        renderMiniForecastIntoCard(slug, json);
      } catch (e) {
        if (reqId !== forecastState.reqId) return;
        console.error("FWE Forecast fetch error:", e);
        renderForecastEmptyBig("No hay datos de forecast");
      }
    }

    function focusCenterBySlug(slug) {
      slug = normalizeStr(slug);
      if (!slug) return;

      // ✅ sync URL
      setUrlSelectedCenter(slug);

      setActiveCard(slug);

      const marker = markersBySlug[slug];
      if (marker) {
        const latlng = marker.getLatLng();
        const currentZoom = map.getZoom ? map.getZoom() : cfg.zoom || 6;
        const targetZoom = Math.max(10, currentZoom + 2, cfg.zoom || 6);

        if (markersLayer && typeof markersLayer.zoomToShowLayer === "function") {
          markersLayer.zoomToShowLayer(marker, () => {
            map.setView(latlng, targetZoom, { animate: true });
            marker.openPopup();
          });
        } else {
          map.setView(latlng, targetZoom, { animate: true });
          marker.openPopup();
        }
      }

      loadForecastBigForSlug(slug);

      // ✅ scroll al forecast (pro)
      scrollToForecast();
    }

    // ---- LISTA
    function renderList(items) {
      if (!Array.isArray(items) || items.length === 0) {
        listWrap.innerHTML = '<div class="fwe-ui-empty">No hay centros para mostrar.</div>';
        renderForecastEmptyBig("Selecciona un centro para ver el forecast");
        return;
      }

      // guardar centros para Top picks
      centerBySlug.clear();
      (items || []).forEach((c) => {
        const slug = normalizeStr(c.source_slug || "");
        if (slug) centerBySlug.set(slug, c);
      });

      const html = items
        .map((c) => {
          const slug = normalizeStr(c.source_slug || "");
          const title = escHtml(c.title || c.source_slug || "Centro");
          const meta = escHtml([c.country, c.region].filter(Boolean).join(" · "));
          const tz = c.timezone ? ` · ${escHtml(c.timezone)}` : "";

          // ✅ USAR EL PERMALINK TAL CUAL VIENE DEL API
          const linkUrl = c.permalink ? String(c.permalink) : "#";

          return `
            <div class="fwe-card" role="button" tabindex="0" data-slug="${escHtml(slug)}">
              <div class="fwe-card-title">${title}</div>
              <div class="fwe-card-meta">${meta}${tz}</div>
              <div class="fwe-card-slug"><code>${escHtml(slug)}</code></div>

              <div class="fwe-card-forecast" data-slug="${escHtml(slug)}">
                <span class="fwe-forecast-loading">Cargando meteo…</span>
              </div>

              ${
                c.permalink
                  ? `<div class="fwe-card-actions"><a class="fwe-card-link" href="${escHtml(linkUrl)}">Ver centro</a></div>`
                  : ""
              }
            </div>
          `;
        })
        .join("");

      listWrap.innerHTML = `<div class="fwe-cards">${html}</div>`;

      listWrap.querySelectorAll(".fwe-card[data-slug]").forEach((card) => {
        const slug = card.getAttribute("data-slug");

        card.addEventListener("click", (e) => {
          if (e.target && e.target.closest("a")) return;
          focusCenterBySlug(slug);
        });

        card.addEventListener("keydown", (e) => {
          if (e.key === "Enter" || e.key === " ") {
            if (document.activeElement && document.activeElement.closest("a")) return;
            e.preventDefault();
            focusCenterBySlug(slug);
          }
        });
      });
    }

    // ---- MARKERS
    function renderMarkers(items) {
      clearMarkers();
      markersBySlug = {};
      const points = [];

      items.forEach((c) => {
        const lat = parseFloat(c.lat);
        const lon = parseFloat(c.lon);
        if (!Number.isFinite(lat) || !Number.isFinite(lon)) return;

        points.push([lat, lon]);

        const slug = normalizeStr(c.source_slug || "");
        const title = escHtml(c.title || c.source_slug || "Centro");
        const meta = escHtml([c.country, c.region, c.timezone].filter(Boolean).join(" · "));

        const base = c.permalink ? String(c.permalink) : "";
        const linkUrl = base ? addOrReplaceQueryParam(base, "ski_center", slugToUrlParam(slug)) : "";
        const link = linkUrl ? `<div class="fwe-popup-link"><a href="${escHtml(linkUrl)}">Ver centro</a></div>` : "";

        const html = `
          <div class="fwe-popup">
            <div class="fwe-popup-title">${title}</div>
            ${meta ? `<div class="fwe-popup-meta">${meta}</div>` : ""}
            ${link}
          </div>
        `;

        const marker = L.marker([lat, lon]).bindPopup(html).addTo(markersLayer);

        if (slug) {
          markersBySlug[slug] = marker;
          marker.on("click", () => focusCenterBySlug(slug));
        }
      });

      if (points.length === 0) {
        map.setView([40.4168, -3.7038], cfg.zoom || 6);
        return;
      }

      if (points.length === 1) {
        map.setView(points[0], Math.max(6, cfg.zoom || 6));
        return;
      }

      map.fitBounds(points, { padding: [30, 30] });
    }

    // ---- FILTERS
    function populateFiltersFromData(items) {
      const countries = uniq(items.map((c) => normalizeStr(c.country)).filter(Boolean)).sort();
      const regionsByCountry = {};

      items.forEach((c) => {
        const country = normalizeStr(c.country);
        const region = normalizeStr(c.region);
        if (!country || !region) return;
        regionsByCountry[country] = regionsByCountry[country] || new Set();
        regionsByCountry[country].add(region);
      });

      if (countrySel.options.length <= 1) {
        countries.forEach((name) => {
          const opt = document.createElement("option");
          opt.value = name;
          opt.textContent = name;
          countrySel.appendChild(opt);
        });
      }

      function updateRegions() {
        const selected = normalizeStr(countrySel.value);
        regionSel.innerHTML = '<option value="">Región (todas)</option>';

        if (!selected || !regionsByCountry[selected]) {
          regionSel.disabled = true;
          return;
        }

        Array.from(regionsByCountry[selected]).sort().forEach((r) => {
          const opt = document.createElement("option");
          opt.value = r;
          opt.textContent = r;
          regionSel.appendChild(opt);
        });

        regionSel.disabled = false;
      }

      if (!countrySel.__fweBound) {
        countrySel.addEventListener("change", updateRegions);
        countrySel.__fweBound = true;
      }
      updateRegions();
    }

    function getUrlSelectedSlug() {
      try {
        const sp = new URLSearchParams(window.location.search);

        const fwe = normalizeStr(sp.get("fwe_center") || "");
        if (fwe) return fwe;

        const ski = normalizeStr(sp.get("ski_center") || "");
        if (ski) return urlParamToSlug(ski);

        return "";
      } catch (e) {
        return "";
      }
    }

    // ---- Fetch JSON with automatic fallback URL (?rest_route=)
    async function fetchJSON(primaryUrl, fallbackUrl) {
      async function tryFetch(url) {
        var r = await fetch(url, { credentials: "same-origin" });
        var text = await r.text();
        if (!r.ok) throw new Error("HTTP " + r.status + " " + r.statusText + " :: " + text.slice(0, 200));
        return JSON.parse(text);
      }
      try {
        return await tryFetch(primaryUrl);
      } catch (err) {
        if (fallbackUrl && fallbackUrl !== primaryUrl) {
          console.warn("FWE: primary REST URL failed, trying fallback:", err.message);
          return await tryFetch(fallbackUrl);
        }
        throw err;
      }
    }

    // ---- FETCH centers
    async function fetchCenters() {
      setText(root, ".fwe-ui-status", "Cargando...");
      setText(root, ".fwe-ui-count", "");

      var params = {
        q: normalizeStr(qInput.value),
        country: normalizeStr(countrySel.value),
        region: normalizeStr(regionSel.value),
        limit: cfg.limit || 200,
        offset: 0,
      };

      var qStr = qs(params);
      var url = cfg.restUrl + "?" + qStr;
      var urlAlt = cfg.restUrlAlt ? cfg.restUrlAlt + "&" + qStr : null;

      try {
        var json = await fetchJSON(url, urlAlt);
        var items = json && Array.isArray(json.data) ? json.data : [];

        setText(root, ".fwe-ui-status", "");
        setText(root, ".fwe-ui-count", items.length ? `${items.length} centros` : "0 centros");

        populateFiltersFromData(items);
        renderMarkers(items);
        renderList(items);

        // mini forecast cards (esto dispara ranking)
        loadMiniForecastForItems(items);

        const wanted = getUrlSelectedSlug();
        const firstSlug = normalizeStr(items[0] && items[0].source_slug ? items[0].source_slug : "");
        const exists = wanted && items.some((c) => normalizeStr(c.source_slug) === wanted);
        const target = exists ? wanted : firstSlug;

        function focusWhenMapReady(slug, triesLeft = 20) {
          slug = normalizeStr(slug);
          if (!slug) return;

          map.whenReady(() => {
            map.invalidateSize(true);

            const marker = markersBySlug[slug];

            if (marker) {
              requestAnimationFrame(() => {
                requestAnimationFrame(() => {
                  focusCenterBySlug(slug);
                });
              });
              return;
            }

            if (triesLeft > 0) {
              setTimeout(() => focusWhenMapReady(slug, triesLeft - 1), 120);
            } else {
              loadForecastBigForSlug(slug);
            }
          });
        }

        if (target) {
          setTimeout(() => focusWhenMapReady(target), 250);
        } else {
          renderForecastEmptyBig("Selecciona un centro para ver el forecast");
        }

        setTimeout(() => map.invalidateSize(true), 50);
      } catch (e) {
        console.error("FWE Centers UI fetch error:", e);
        setText(root, ".fwe-ui-status", "Error cargando centros: " + (e.message || e));
        setText(root, ".fwe-ui-count", "");
        renderMarkers([]);
        listWrap.innerHTML = '<div class="fwe-ui-empty">No hay centros para mostrar.</div>';
        renderForecastEmptyBig("Selecciona un centro para ver el forecast");
        setTimeout(() => map.invalidateSize(true), 50);
      }
    }

    applyBtn.addEventListener("click", fetchCenters);
    resetBtn.addEventListener("click", function () {
      qInput.value = "";
      countrySel.value = "";
      regionSel.value = "";
      regionSel.disabled = true;
      fetchCenters();
    });


    if (sortSel && !sortSel.__fweBound) {
      sortSel.addEventListener("change", () => {
        sortMode = sortSel.value || "top";
        scheduleReorderList();
      });
      sortSel.__fweBound = true;
    }



    qInput.addEventListener("keydown", function (e) {
      if (e.key === "Enter") fetchCenters();
    });

    // init
    renderForecastEmptyBig("Selecciona un centro para ver el forecast");
    fetchCenters();
  }

  function boot() {
    if (!window.FWE_CENTERS_UI) return;
    Object.keys(window.FWE_CENTERS_UI).forEach((id) => initUI(window.FWE_CENTERS_UI[id]));
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", boot);
  } else {
    boot();
  }
})();
