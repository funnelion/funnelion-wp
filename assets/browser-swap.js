/**
 * Funnelion browser-mode number swap (see src/BrowserSwap.php).
 *
 * Asks this site's /wp-json/funnelion/v1/session for the visitor's
 * numbers after the page has loaded and places them by the zones' CSS
 * selectors. Same rules as the server mode's SelectorSwapper: the href
 * is rewritten, and inside the link only the text runs and
 * title/alt/aria-label values that spell the link's current address are
 * replaced, so icons and styling survive. Fail-silent: on any error the
 * page keeps the numbers it was printed with.
 */
(function () {
  "use strict";

  var cfg = window.FunnelionWP;
  if (!cfg || !cfg.endpoint || !window.fetch) return;

  var CACHE_KEY = "funnelion_wp_zones";
  var ATTRS = ["title", "alt", "aria-label"];

  // Elements each selector matched the first time. A selector usually
  // names the printed href (a[href="tel:+3706…"]), which no longer
  // matches once it has been swapped, so a second pass (fresh response
  // after the cached one) has to find the same elements again.
  var matched = {};

  function ready(fn) {
    if (document.readyState === "loading") {
      document.addEventListener("DOMContentLoaded", fn);
    } else {
      fn();
    }
  }

  ready(function () {
    // A repeat page view within the TTL shows the numbers at once rather
    // than after the round-trip. The fetch below still runs: it is what
    // tells Funnelion about this page and keeps the assignment alive.
    var cached = readCache();
    if (cached) applyZones(cached);

    fetch(cfg.endpoint, {
      method: "POST",
      credentials: "same-origin",
      headers: { "Content-Type": "application/json", Accept: "application/json" },
      body: JSON.stringify({
        url: window.location.href,
        referrer: document.referrer || null,
        language: cfg.language || document.documentElement.lang || null,
      }),
    })
      .then(function (r) {
        return r.ok ? r.json() : null;
      })
      .then(function (data) {
        if (!data || !data.zones) return;
        applyZones(data.zones);
        writeCache(data.zones);
      })
      .catch(function () {
        /* fail-open: the printed numbers stay */
      });
  });

  function applyZones(zones) {
    for (var z = 0; z < zones.length; z++) {
      var zone = zones[z];
      if (!zone || !zone.href || !zone.selectors) continue;
      for (var s = 0; s < zone.selectors.length; s++) {
        var nodes = elementsFor(zone.selectors[s]);
        for (var n = 0; n < nodes.length; n++) {
          try {
            swapElement(nodes[n], zone);
          } catch (e) {
            /* leave this element as printed */
          }
        }
      }
    }
  }

  function elementsFor(selector) {
    if (!matched[selector]) {
      try {
        matched[selector] = Array.prototype.slice.call(document.querySelectorAll(selector));
      } catch (e) {
        matched[selector] = [];
      }
    }
    return matched[selector];
  }

  function swapElement(el, zone) {
    var isEmail = zone.kind === "email";
    var oldHref = el.getAttribute("href") || "";
    var matcher = addressMatcher(isEmail, oldHref);

    if (el.tagName === "A" && /^(tel|mailto):/i.test(oldHref)) {
      // Keep a mailto's ?subject=… — only the address changes.
      var q = isEmail ? oldHref.indexOf("?") : -1;
      el.setAttribute("href", zone.href + (q >= 0 ? oldHref.substring(q) : ""));
    }

    var replaced = 0;
    if (matcher) {
      replaceInAttributes(el, matcher, zone.display);
      var descendants = el.getElementsByTagName("*");
      for (var d = 0; d < descendants.length; d++) {
        replaceInAttributes(descendants[d], matcher, zone.display);
      }

      var walker = document.createTreeWalker(el, NodeFilter.SHOW_TEXT, null);
      var node;
      while ((node = walker.nextNode())) {
        var result = matcher(node.nodeValue, zone.display);
        if (result.count) {
          node.nodeValue = result.text;
          replaced += result.count;
        }
      }
    }

    // Text-only element that doesn't spell its address: replace the text,
    // as the server mode does. Markup we can't place a number in is left
    // alone; the href swap alone still routes the call.
    if (!replaced && el.children.length === 0) {
      el.textContent = zone.display;
    }
  }

  function replaceInAttributes(el, matcher, display) {
    for (var a = 0; a < ATTRS.length; a++) {
      var v = el.getAttribute(ATTRS[a]);
      if (!v) continue;
      var result = matcher(v, display);
      if (result.count) el.setAttribute(ATTRS[a], result.text);
    }
  }

  /**
   * A function rewriting every spelling of the link's address in a
   * string, or null when the href carries none. Phones compare on the
   * last 8 digits, so "+370 678 39400", "+37067839400" and "8 678 39400"
   * all match tel:+37067839400. Emails compare case-insensitively.
   */
  function addressMatcher(isEmail, href) {
    if (isEmail) {
      var address = href.replace(/^mailto:/i, "").split("?")[0];
      try {
        address = decodeURIComponent(address);
      } catch (e) {
        /* keep it encoded */
      }
      if (address.indexOf("@") < 0) return null;
      var re = new RegExp(address.replace(/[.*+?^${}()|[\]\\]/g, "\\$&"), "gi");
      return function (text, next) {
        var count = 0;
        var out = text.replace(re, function () {
          count++;
          return next;
        });
        return { text: out, count: count };
      };
    }

    var digits = href.replace(/\D/g, "");
    if (digits.length < 8) return null;
    var tail = digits.slice(-8);
    return function (text, next) {
      var count = 0;
      var out = text.replace(/\+*\d[\d\s().\- ]{6,}\d/g, function (run) {
        var d = run.replace(/\D/g, "");
        if (d.length >= 8 && d.slice(-8) === tail) {
          count++;
          return next;
        }
        return run;
      });
      return { text: out, count: count };
    };
  }

  function readCache() {
    try {
      var raw = window.sessionStorage.getItem(CACHE_KEY);
      if (!raw) return null;
      var entry = JSON.parse(raw);
      var ttl = (cfg.ttl || 0) * 1000;
      if (!entry || !entry.zones || !ttl || Date.now() - entry.at > ttl) return null;
      return entry.zones;
    } catch (e) {
      return null;
    }
  }

  function writeCache(zones) {
    try {
      window.sessionStorage.setItem(CACHE_KEY, JSON.stringify({ at: Date.now(), zones: zones }));
    } catch (e) {
      /* storage off: just no instant repeat */
    }
  }
})();
