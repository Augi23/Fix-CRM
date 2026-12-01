/*!
 * apple-liquid-glass — dependency-free refractive "Apple Liquid Glass" for the web.
 *
 * Extracted & refactored from the "Liquid Glass For the Web" generator
 * (https://liquid-glass-eta.vercel.app). Physically-based: a Snell's-law
 * refraction profile is baked into a per-size displacement map, then driven
 * through an SVG <feDisplacementMap> on backdrop-filter.
 *
 * Public API:
 *   const handle = attachLiquidGlass(element, options?)  // install + auto-resize
 *   handle.update(partialOptions)                         // change knobs live
 *   handle.render()                                       // force re-render
 *   handle.destroy()                                      // remove everything
 *
 * The maps are regenerated at the element's LIVE pixel size (via ResizeObserver),
 * so one instance works at ANY window size — resize the element and it re-bakes.
 *
 * ⚠ SVG backdrop-filter refraction is CHROMIUM-ONLY (Chrome / Edge / Brave / Arc /
 *   Electron). Safari & Firefox PARSE url() backdrop-filters as valid but silently
 *   don't render them. This module detects Chromium and only wires up the SVG filter
 *   there; elsewhere it leaves --lg-filter unset so the CSS falls back to a frosted
 *   blur (see liquid-glass.css). For real cross-browser refraction use the WebGL path
 *   documented in SKILL.md.
 */

/* ── Surface height profiles across the bezel (x: 0 = outer edge → 1 = inner flat) ── */
const SURFACE_FNS = {
  convex_squircle: (x) => Math.pow(1 - Math.pow(1 - x, 4), 0.25), // Apple-like default
  convex_circle:   (x) => Math.sqrt(1 - (1 - x) * (1 - x)),
  concave:         (x) => 1 - Math.sqrt(1 - (1 - x) * (1 - x)),
  lip: (x) => {
    const convex  = Math.pow(1 - Math.pow(1 - Math.min(x * 2, 1), 4), 0.25);
    const concave = 1 - Math.sqrt(1 - (1 - x) * (1 - x)) + 0.1;
    const t = 6 * x ** 5 - 15 * x ** 4 + 10 * x ** 3; // smootherstep blend
    return convex * (1 - t) + concave * t;
  },
};

/* ── Default knobs — these mirror the generator's slider defaults ── */
export const LIQUID_GLASS_DEFAULTS = {
  surface: 'convex_squircle', // 'convex_squircle' | 'convex_circle' | 'concave' | 'lip'
  radius: 60,                 // px — MUST match the element's border-radius (20–100 typical)
  thickness: 80,              // glass thickness, deeper = stronger lensing (10–200)
  bezel: 60,                  // width of the refracting rim in px (2–60)
  ior: 3.0,                   // refractive index — higher bends light more (1.0–3.0)
  scaleRatio: 1.0,            // displacement strength multiplier (0–2)
  blur: 0.3,                  // backdrop gaussian blur in px (0–8)
  specularOpacity: 0.5,       // brightness of the edge specular highlight (0–1)
  specularSaturation: 4,      // colour boost of the refracted light (0–12)
  // CSS-only appearance (also settable directly via the CSS custom properties):
  tintColor: '#ffffff',       // glass body tint
  tintOpacity: 6,             // % (0–40)
  shadowColor: '#ffffff',     // inner shadow / inner rim highlight colour
  shadowBlur: 20,             // inner shadow blur px (0–40)
  shadowSpread: -5,           // inner shadow spread px (-15–10)
  outerShadowBlur: 24,        // outer drop-shadow blur px (0–50)
};

/* ── Does this engine actually RENDER url() backdrop-filter refraction? ──
 * Only Chromium does. @supports can't tell (Safari/FF parse url() as valid but ignore
 * it), so probe with a Chromium-only capability (Houdini paint) + a UA fallback. */
const SUPPORTS_SVG_BACKDROP =
  (typeof CSS !== 'undefined' && CSS.supports && CSS.supports('background', 'paint(x)')) ||
  (typeof navigator !== 'undefined' && /Chrom(e|ium)\//.test(navigator.userAgent || ''));

/* ── Snell's-law refraction profile: horizontal ray displacement per bezel sample ── */
function calculateRefractionProfile(glassThickness, bezelWidth, heightFn, ior, samples = 128) {
  const eta = 1 / ior;
  function refract(nx, ny) {
    const dot = ny;
    const k = 1 - eta * eta * (1 - dot * dot);
    if (k < 0) return null; // total internal reflection
    const sq = Math.sqrt(k);
    return [-(eta * dot + sq) * nx, eta - (eta * dot + sq) * ny];
  }
  const profile = new Float64Array(samples);
  for (let i = 0; i < samples; i++) {
    const x = i / samples;
    const y = heightFn(x);
    const dx = x < 1 ? 0.0001 : -0.0001;
    const y2 = heightFn(x + dx);
    const deriv = (y2 - y) / dx;
    const mag = Math.sqrt(deriv * deriv + 1);
    const ref = refract(-deriv / mag, -1 / mag);
    if (!ref) { profile[i] = 0; continue; }
    profile[i] = ref[0] * ((y * bezelWidth + glassThickness) / ref[1]);
  }
  return profile;
}

/* ── Rounded-rect-aware displacement map: R=X offset, G=Y offset (128 = neutral) ── */
function generateDisplacementMap(w, h, radius, bezelWidth, profile, maxDisp) {
  const c = document.createElement('canvas');
  c.width = w; c.height = h;
  const ctx = c.getContext('2d');
  const img = ctx.createImageData(w, h);
  const d = img.data;
  for (let i = 0; i < d.length; i += 4) { d[i] = 128; d[i + 1] = 128; d[i + 2] = 0; d[i + 3] = 255; }

  const r = radius, rSq = r * r, r1Sq = (r + 1) ** 2;
  const rBSq = Math.max(r - bezelWidth, 0) ** 2;
  const wB = w - r * 2, hB = h - r * 2, S = profile.length;

  for (let y1 = 0; y1 < h; y1++) {
    for (let x1 = 0; x1 < w; x1++) {
      const x = x1 < r ? x1 - r : x1 >= w - r ? x1 - r - wB : 0;
      const y = y1 < r ? y1 - r : y1 >= h - r ? y1 - r - hB : 0;
      const dSq = x * x + y * y;
      if (dSq > r1Sq || dSq < rBSq) continue;
      const dist = Math.sqrt(dSq);
      const fromSide = r - dist;
      const op = dSq < rSq ? 1 : 1 - (dist - Math.sqrt(rSq)) / (Math.sqrt(r1Sq) - Math.sqrt(rSq));
      if (op <= 0 || dist === 0) continue;
      const cos = x / dist, sin = y / dist;
      const bi = Math.min(((fromSide / bezelWidth) * S) | 0, S - 1);
      const disp = profile[bi] || 0;
      const dX = (-cos * disp) / maxDisp, dY = (-sin * disp) / maxDisp;
      const idx = (y1 * w + x1) * 4;
      d[idx] = (128 + dX * 127 * op + 0.5) | 0;
      d[idx + 1] = (128 + dY * 127 * op + 0.5) | 0;
    }
  }
  ctx.putImageData(img, 0, 0);
  return c.toDataURL();
}

/* ── Specular highlight map: bright edge glints along a light direction ── */
function generateSpecularMap(w, h, radius, bezelWidth, angle = Math.PI / 3) {
  const c = document.createElement('canvas');
  c.width = w; c.height = h;
  const ctx = c.getContext('2d');
  const img = ctx.createImageData(w, h);
  const d = img.data;
  d.fill(0);

  const r = radius, rSq = r * r, r1Sq = (r + 1) ** 2;
  const rBSq = Math.max(r - bezelWidth, 0) ** 2;
  const wB = w - r * 2, hB = h - r * 2;
  const sv = [Math.cos(angle), Math.sin(angle)];

  for (let y1 = 0; y1 < h; y1++) {
    for (let x1 = 0; x1 < w; x1++) {
      const x = x1 < r ? x1 - r : x1 >= w - r ? x1 - r - wB : 0;
      const y = y1 < r ? y1 - r : y1 >= h - r ? y1 - r - hB : 0;
      const dSq = x * x + y * y;
      if (dSq > r1Sq || dSq < rBSq) continue;
      const dist = Math.sqrt(dSq);
      const fromSide = r - dist;
      const op = dSq < rSq ? 1 : 1 - (dist - Math.sqrt(rSq)) / (Math.sqrt(r1Sq) - Math.sqrt(rSq));
      if (op <= 0 || dist === 0) continue;
      const cos = x / dist, sin = -y / dist;
      const dot = Math.abs(cos * sv[0] + sin * sv[1]);
      const edge = Math.sqrt(Math.max(0, 1 - (1 - fromSide) ** 2));
      const coeff = dot * edge;
      const col = (255 * coeff) | 0;
      const alpha = (col * coeff * op) | 0;
      const idx = (y1 * w + x1) * 4;
      d[idx] = col; d[idx + 1] = col; d[idx + 2] = col; d[idx + 3] = alpha;
    }
  }
  ctx.putImageData(img, 0, 0);
  return c.toDataURL();
}

/* ── Shared hidden <svg> that holds every instance's <filter> (sRGB is important) ── */
function ensureDefs() {
  let svg = document.getElementById('lg-filter-host');
  if (!svg) {
    svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    svg.setAttribute('id', 'lg-filter-host');
    svg.setAttribute('width', '0');
    svg.setAttribute('height', '0');
    svg.setAttribute('color-interpolation-filters', 'sRGB'); // else linearRGB washes it out
    svg.style.cssText = 'position:absolute;width:0;height:0;overflow:hidden;pointer-events:none';
    const defs = document.createElementNS('http://www.w3.org/2000/svg', 'defs');
    svg.appendChild(defs);
    document.body.appendChild(svg);
  }
  return svg.firstChild; // <defs>
}

/* Primitives ONLY — the parent <filter> (id + region) is created once in
 * attachLiquidGlass. Assigning a full <filter> here would nest a second <filter>
 * with the same id, leaving the referenced (outer) filter with no primitives. */
function filterPrimitives(w, h, dispUrl, specUrl, scale, blurAmt, specSat, specOpacity) {
  return `
      <feGaussianBlur in="SourceGraphic" stdDeviation="${blurAmt}" result="blurred_source" />
      <feImage href="${dispUrl}" x="0" y="0" width="${w}" height="${h}" result="disp_map" />
      <feDisplacementMap in="blurred_source" in2="disp_map"
        scale="${scale}" xChannelSelector="R" yChannelSelector="G" result="displaced" />
      <feColorMatrix in="displaced" type="saturate" values="${specSat}" result="displaced_sat" />
      <feImage href="${specUrl}" x="0" y="0" width="${w}" height="${h}" result="spec_layer" />
      <feComposite in="displaced_sat" in2="spec_layer" operator="in" result="spec_masked" />
      <feComponentTransfer in="spec_layer" result="spec_faded">
        <feFuncA type="linear" slope="${specOpacity}" />
      </feComponentTransfer>
      <feBlend in="spec_masked" in2="displaced" mode="normal" result="with_sat" />
      <feBlend in="spec_faded" in2="with_sat" mode="normal" />`;
}

function hexToRgbTriplet(hex) {
  const r = parseInt(hex.slice(1, 3), 16);
  const g = parseInt(hex.slice(3, 5), 16);
  const b = parseInt(hex.slice(5, 7), 16);
  return `${r}, ${g}, ${b}`;
}

let __lgSeq = 0;

/**
 * Attach the Liquid Glass effect to an element.
 * The element should carry the `.liquid-glass` class (see liquid-glass.css) and
 * have an explicit size + border-radius. Returns a control handle.
 */
export function attachLiquidGlass(el, options = {}) {
  if (!el) throw new Error('attachLiquidGlass: element is required');
  let opts = { ...LIQUID_GLASS_DEFAULTS, ...options };
  let destroyed = false;

  const defs = ensureDefs();
  const id = `lg-${++__lgSeq}-${Math.random().toString(36).slice(2, 7)}`;
  const filter = document.createElementNS('http://www.w3.org/2000/svg', 'filter');
  filter.setAttribute('id', id);
  filter.setAttribute('x', '0%');
  filter.setAttribute('y', '0%');
  filter.setAttribute('width', '100%');
  filter.setAttribute('height', '100%');
  defs.appendChild(filter);

  el.classList.add('liquid-glass');
  // Only Chromium renders url() backdrop-filter refraction. Elsewhere leave --lg-filter
  // unset so the CSS var() fallback (frosted blur) applies — see liquid-glass.css.
  if (SUPPORTS_SVG_BACKDROP) el.style.setProperty('--lg-filter', `url(#${id})`);

  function applyAppearance() {
    const s = el.style;
    s.setProperty('--lg-radius', opts.radius + 'px');
    s.setProperty('--lg-tint-color', hexToRgbTriplet(opts.tintColor));
    s.setProperty('--lg-tint-opacity', (opts.tintOpacity / 100).toFixed(3));
    s.setProperty('--lg-shadow-color', opts.shadowColor);
    s.setProperty('--lg-shadow-blur', opts.shadowBlur + 'px');
    s.setProperty('--lg-shadow-spread', opts.shadowSpread + 'px');
    s.setProperty('--lg-outer-shadow-blur', opts.outerShadowBlur + 'px');
  }

  let lastSig = '';
  function render() {
    if (destroyed || !SUPPORTS_SVG_BACKDROP) return; // Safari/FF use the CSS blur fallback
    const w = el.offsetWidth, h = el.offsetHeight;
    if (w < 2 || h < 2) return;
    // Clamp radius to the element (the browser clamps border-radius the same way), so
    // the baked map and the visible corner agree even for extreme radii.
    const r = Math.min(opts.radius, Math.floor(Math.min(w, h) / 2));
    el.style.setProperty('--lg-radius', r + 'px');
    const heightFn = SURFACE_FNS[opts.surface] || SURFACE_FNS.convex_squircle;
    const clampedBezel = Math.min(opts.bezel, r - 1, Math.min(w, h) / 2 - 1);
    // Skip redundant re-bakes: ResizeObserver can fire without a real size change, and
    // appearance-only update()s don't affect the maps.
    const sig = [w, h, r, opts.surface, opts.thickness, clampedBezel, opts.ior,
      opts.scaleRatio, opts.blur, opts.specularSaturation, opts.specularOpacity].join('|');
    if (sig === lastSig) return;
    lastSig = sig;
    const profile = calculateRefractionProfile(opts.thickness, clampedBezel, heightFn, opts.ior, 128);
    const maxDisp = Math.max(...Array.from(profile).map(Math.abs)) || 1;
    const dispUrl = generateDisplacementMap(w, h, r, clampedBezel, profile, maxDisp);
    const specUrl = generateSpecularMap(w, h, r, clampedBezel * 2.5);
    const scale = maxDisp * opts.scaleRatio;
    filter.innerHTML = filterPrimitives(w, h, dispUrl, specUrl, scale, opts.blur, opts.specularSaturation, opts.specularOpacity);
  }

  let rafId = 0;
  function schedule() { cancelAnimationFrame(rafId); rafId = requestAnimationFrame(render); }

  applyAppearance();
  // Two rAFs so the first render happens after layout has settled.
  let bootId = requestAnimationFrame(() => { bootId = requestAnimationFrame(render); });

  const ro = new ResizeObserver(schedule);
  ro.observe(el);

  return {
    id,
    render,
    update(next = {}) { opts = { ...opts, ...next }; applyAppearance(); schedule(); },
    destroy() {
      destroyed = true;
      ro.disconnect();
      cancelAnimationFrame(rafId);
      cancelAnimationFrame(bootId);
      filter.remove();
      el.classList.remove('liquid-glass');
      ['--lg-filter','--lg-radius','--lg-tint-color','--lg-tint-opacity','--lg-shadow-color',
       '--lg-shadow-blur','--lg-shadow-spread','--lg-outer-shadow-blur'].forEach((v) => el.style.removeProperty(v));
    },
  };
}

/* ── Ready-made presets (feel free to spread + override) ── */
export const LIQUID_GLASS_PRESETS = {
  // Soft, subtle — panels, cards, sidebars.
  panel:  { ior: 1.6, thickness: 40, bezel: 24, scaleRatio: 0.8, blur: 1.5, specularOpacity: 0.35, tintOpacity: 8, radius: 28 },
  // Punchy Apple-control-center look — pills, buttons, toggles.
  control:{ ior: 3.0, thickness: 80, bezel: 60, scaleRatio: 1.0, blur: 0.3, specularOpacity: 0.5, tintOpacity: 6, radius: 40 },
  // Heavy lens — hero widgets, big glass slabs.
  lens:   { ior: 3.0, thickness: 160, bezel: 60, scaleRatio: 1.4, blur: 0.5, specularOpacity: 0.6, tintOpacity: 5, radius: 80 },
};

export default attachLiquidGlass;
