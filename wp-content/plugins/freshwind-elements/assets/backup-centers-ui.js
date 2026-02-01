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

  function fmtNum(n, d = 0) {
    const x = Number(n);
    if (!Number.isFinite(x)) return "—";
    return x.toFixed(d);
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
    const forecastWrap = el(root, ".fwe-ui-forecast");

    setText(root, ".fwe-ui-status", "Cargando...");
    setText(root, ".fwe-ui-count", "");

    // ---- MAPA BASE SIEMPRE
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

    const markersLayer = (L.markerClusterGroup ? L.markerClusterGroup() : L.layerGroup()).addTo(map);

    function clearMarkers() {
      markersLayer.clearLayers();
    }

    // Guardamos markers por slug para enfocar desde la lista
    let markersBySlug = {};

    function focusCenterBySlug(slug) {
      if (!slug) return;
      const marker = markersBySlug[slug];
      if (!marker) return;

      const latlng = marker.getLatLng();
      const targetZoom = Math.max(10, cfg.zoom || 6);

      map.setView(latlng, targetZoom, { animate: true });
      marker.openPopup();
    }

    // ---- FORECAST
    function setForecastHtml(html) {
      if (!forecastWrap) return;
      forecastWrap.innerHTML = html;
    }

    function showForecastLoading(title) {
      setForecastHtml(`
        <div class="fwe-forecast">
          <div class="fwe-forecast-title">${title ? title : "Forecast"}</div>
          <div class="fwe-forecast-body">Cargando forecast…</div>
        </div>
      `);
    }

    function showNoForecast(msg) {
      setForecastHtml(`
        <div class="fwe-forecast">
          <div class="fwe-forecast-title">Forecast</div>
          <div class="fwe-forecast-body">${msg || "No hay datos de forecast"}</div>
        </div>
      `);
    }

    function renderForecast(json) {
      // Esperamos estructura: { ok:true, center:{...}, data:{ daily:{ time:[], temperature_2m_min:[], temperature_2m_max:[], snowfall_sum:[], wind_speed_10m_max:[] } } }
      const centerTitle = json?.center?.title || json?.center?.slug || "Centro";
      const daily = json?.data?.daily;

      if (!daily || !Array.isArray(daily.time) || daily.time.length === 0) {
        showNoForecast("No hay datos de forecast");
        return;
      }

      const days = daily.time.slice(0, 6).map((dateStr, i) => {
        const tmin = daily.temperature_2m_min?.[i];
        const tmax = daily.temperature_2m_max?.[i];
        const snow = daily.snowfall_sum?.[i];
        const wind = daily.wind_speed_10m_max?.[i];

        return `
          <div class="fwe-forecast-day">
            <div class="fwe-forecast-date">${dateStr}</div>
            <div class="fwe-forecast-row">
              <span>Temp</span>
              <strong>${fmtNum(tmin, 0)}° / ${fmtNum(tmax, 0)}°</strong>
            </div>
            <div class="fwe-forecast-row">
              <span>Nieve</span>
              <strong>${fmtNum(snow, 1)} cm</strong>
            </div>
            <div class="fwe-forecast-row">
              <span>Viento</span>
              <strong>${fmtNum(wind, 0)} km/h</strong>
            </div>
          </div>
        `;
      });

      setForecastHtml(`
        <div class="fwe-forecast">
          <div class="fwe-forecast-title">Forecast · ${centerTitle}</div>
          <div class="fwe-forecast-grid">
            ${days.join("")}
          </div>
        </div>
      `);
    }

    async function loadForecastBySlug(slug, title) {
      if (!forecastWrap) return; // si no existe el div, no hacemos nada

      if (!cfg.forecastUrl) {
        showNoForecast("Falta forecastUrl en config (PHP).");
        return;
      }

      if (!slug) {
        showNoForecast("Selecciona un centro.");
        return;
      }

      showForecastLoading(title);

      // cfg.forecastUrl viene con barra final: .../forecast/
      const url = cfg.forecastUrl + encodeURIComponent(slug) + "?" + qs({ force: 0, v: Date.now() });

      try {
        const r = await fetch(url, { credentials: "same-origin" });
        const text = await r.text();
        if (!r.ok) throw new Error(`HTTP ${r.status} ${r.statusText} :: ${text.slice(0, 200)}`);

        let json;
        try {
          json = JSON.parse(text);
        } catch (e) {
          throw new Error(`No es JSON. Primeros 200: ${text.slice(0, 200)}`);
        }

        if (!json || json.ok !== true) {
          showNoForecast("No hay datos de forecast");
          return;
        }

        renderForecast(json);
      } catch (e) {
        console.error("Forecast error:", e);
        showNoForecast("No hay datos de forecast");
      }
    }

    function renderList(items) {
      if (!Array.isArray(items) || items.length === 0) {
        listWrap.innerHTML = '<div class="fwe-ui-empty">No hay centros para mostrar.</div>';
        return;
      }

      const html = items
        .map((c) => {
          const title = c.title || c.source_slug || "Centro";
          const meta = [c.country, c.region].filter(Boolean).join(" · ");
          const tz = c.timezone ? ` · ${c.timezone}` : "";
          const link = c.permalink || "#";
          const slug = c.source_slug || "";

          return `
            <div class="fwe-card" role="button" tabindex="0" data-slug="${slug}" data-title="${title}">
              <div class="fwe-card-title">${title}</div>
              <div class="fwe-card-meta">${meta}${tz}</div>
              <div class="fwe-card-slug"><code>${slug}</code></div>
              <div class="fwe-card-cta"><a href="${link}">Ver centro</a></div>
            </div>
          `;
        })
        .join("");

      listWrap.innerHTML = `<div class="fwe-cards">${html}</div>`;

      // Card: centra mapa + abre popup + carga forecast (pero NO si clickea el link)
      listWrap.querySelectorAll(".fwe-card[data-slug]").forEach((card) => {
        const slug = card.getAttribute("data-slug");
        const title = card.getAttribute("data-title") || "";

        card.addEventListener("click", (e) => {
          if (e.target && e.target.closest("a")) return; // link interno navega
          focusCenterBySlug(slug);
          loadForecastBySlug(slug, title);
        });

        card.addEventListener("keydown", (e) => {
          if (e.key === "Enter" || e.key === " ") {
            if (document.activeElement && document.activeElement.closest("a")) return;
            e.preventDefault();
            focusCenterBySlug(slug);
            loadForecastBySlug(slug, title);
          }
        });
      });
    }

    function renderMarkers(items) {
      clearMarkers();
      markersBySlug = {};
      const points = [];

      items.forEach((c) => {
        const lat = parseFloat(c.lat);
        const lon = parseFloat(c.lon);
        if (!Number.isFinite(lat) || !Number.isFinite(lon)) return;

        points.push([lat, lon]);

        const title = c.title || c.source_slug || "Centro";
        const meta = [c.country, c.region, c.timezone].filter(Boolean).join(" · ");
        const link = c.permalink ? `<div class="fwe-popup-link"><a href="${c.permalink}">Ver centro</a></div>` : "";

        const html = `
          <div class="fwe-popup">
            <div class="fwe-popup-title">${title}</div>
            ${meta ? `<div class="fwe-popup-meta">${meta}</div>` : ""}
            ${link}
          </div>
        `;

        const marker = L.marker([lat, lon]).bindPopup(html).addTo(markersLayer);

        if (c.source_slug) markersBySlug[c.source_slug] = marker;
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

    async function fetchCenters() {
      setText(root, ".fwe-ui-status", "Cargando...");
      setText(root, ".fwe-ui-count", "");

      const params = {
        q: normalizeStr(qInput.value),
        country: normalizeStr(countrySel.value),
        region: normalizeStr(regionSel.value),
        limit: cfg.limit || 200,
        offset: 0,
        v: Date.now(),
      };

      const url = cfg.restUrl + "?" + qs(params);

      try {
        const r = await fetch(url, { credentials: "same-origin" });
        const text = await r.text();

        if (!r.ok) throw new Error(`HTTP ${r.status} ${r.statusText} :: ${text.slice(0, 200)}`);

        let json;
        try {
          json = JSON.parse(text);
        } catch (e) {
          throw new Error(`No es JSON. Primeros 200: ${text.slice(0, 200)}`);
        }

        const items = json && Array.isArray(json.data) ? json.data : [];

        setText(root, ".fwe-ui-status", "");
        setText(root, ".fwe-ui-count", items.length ? `${items.length} centros` : "0 centros");

        populateFiltersFromData(items);
        renderMarkers(items);
        renderList(items);

        // Si hay 1+ centros, inicializa forecast del primero (opcional)
        if (items.length && items[0]?.source_slug) {
          loadForecastBySlug(items[0].source_slug, items[0].title || items[0].source_slug);
        } else if (forecastWrap) {
          showNoForecast("Selecciona un centro.");
        }

        setTimeout(() => map.invalidateSize(true), 50);
      } catch (e) {
        console.error("FWE Centers UI fetch error:", e);
        setText(root, ".fwe-ui-status", "Error cargando centros.");
        setText(root, ".fwe-ui-count", "");

        renderMarkers([]);
        renderList([]);
        if (forecastWrap) showNoForecast("No hay datos de forecast");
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

    qInput.addEventListener("keydown", function (e) {
      if (e.key === "Enter") fetchCenters();
    });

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
