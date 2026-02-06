(function () {
  function qs(params) {
    const esc = encodeURIComponent;
    return Object.keys(params)
      .filter((k) => params[k] !== "" && params[k] !== null && typeof params[k] !== "undefined")
      .map((k) => esc(k) + "=" + esc(params[k]))
      .join("&");
  }

  function setStatus(mapId, msg) {
    const el = document.querySelector('.fwe-centers-map-status[data-for="' + mapId + '"]');
    if (el) el.textContent = msg || "";
  }

  function initOne(cfg) {
    const el = document.getElementById(cfg.mapId);
    if (!el) return;

    setStatus(cfg.mapId, "Cargando centros...");

    var url = cfg.restUrl + "?" + qs(cfg.filters);
    var urlAlt = cfg.restUrlAlt ? cfg.restUrlAlt + "&" + qs(cfg.filters) : null;

    function tryFetch(fetchUrl) {
      return fetch(fetchUrl, { credentials: "same-origin" })
        .then(function(r) {
          if (!r.ok) throw new Error("HTTP " + r.status);
          return r.json();
        });
    }

    tryFetch(url)
      .catch(function(err) {
        if (urlAlt && urlAlt !== url) {
          console.warn("FWE Map: primary URL failed, trying fallback:", err.message);
          return tryFetch(urlAlt);
        }
        throw err;
      })
      .then((json) => {
        const data = json && json.data ? json.data : [];
        if (!Array.isArray(data) || data.length === 0) {
          setStatus(cfg.mapId, "No hay centros para mostrar.");
          // mapa base igual
        } else {
          setStatus(cfg.mapId, "");
        }

        // Centro inicial: promedio de puntos o fallback España
        let centerLat = 40.4168;
        let centerLon = -3.7038;

        const points = data
          .map((x) => ({ lat: parseFloat(x.lat), lon: parseFloat(x.lon) }))
          .filter((p) => Number.isFinite(p.lat) && Number.isFinite(p.lon));
        
        if (points.length) {
          centerLat = points.reduce((a, p) => a + p.lat, 0) / points.length;
          centerLon = points.reduce((a, p) => a + p.lon, 0) / points.length;
        }
        
        const map = L.map(cfg.mapId).setView([centerLat, centerLon], cfg.zoom || 6);
        
        L.tileLayer("https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png", {
          maxZoom: 19,
          attribution: "&copy; OpenStreetMap",
        }).addTo(map);
        
        const markersLayer = (L.markerClusterGroup ? L.markerClusterGroup() : L.layerGroup()).addTo(map);
        
        // 👇 antes era: const points = [];
        const markerPoints = [];

        
        data.forEach((c) => {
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
        
          L.marker([lat, lon]).bindPopup(html).addTo(markersLayer);
        });
        
        if (points.length > 1) {
          map.fitBounds(points, { padding: [30, 30] });
        } else if (points.length === 1) {
          map.setView(points[0], cfg.zoom || 8);
        }

      })
      .catch((e) => {
        console.error("FWE Map fetch error:", e);
        setStatus(cfg.mapId, "Error cargando centros: " + (e.message || e));
      });
  }

  function boot() {
    if (!window.FWE_MAPS) return;
    Object.keys(window.FWE_MAPS).forEach((id) => initOne(window.FWE_MAPS[id]));
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", boot);
  } else {
    boot();
  }
})();
