// ===== Hydromet thimble builder — engineering core (no 3D dependency) =====
// Flange data checked against Stirlings Australia (stirlings.au) 316/L flat-face plate slip-on flanges, Dec 2026.
// Drilling matches AS 2129 Table E / AS 4087 PN16; thicknesses are Stirlings' stocked plate flanges.
// Exception: Stirlings has no AS 4087 PN16 DN125 plate flange; that row uses the standard drilling and the
// Table E DN125 thickness and is flagged `confirm` until checked.
// KEEP IN SYNC with includes/class-htb-core.php, which recalculates every quote on the server.
// 316 stainless Sch10S pipe: DN -> [OD, wall] (mm)
const PIPE = {
  50: [60.3, 2.77],
  65: [73.0, 3.05],
  80: [88.9, 3.05],
  100: [114.3, 3.05],
  125: [141.3, 3.4],
  150: [168.3, 3.4],
  200: [219.1, 3.76],
  250: [273.1, 4.19],
  300: [323.9, 4.57],
};
const SIZES = Object.keys(PIPE).map(Number);

// Flange rows: DN -> [OD, PCD, bolts, bolt size, hole Ø, thickness]
const FLANGES = {
  E: {
    name: "AS 2129 Table E",
    short: "Table E",
    rows: {
      50: [150, 114, 4, "M16", 18, 10],
      65: [165, 127, 4, "M16", 18, 10],
      80: [185, 146, 4, "M16", 18, 10],
      100: [215, 178, 8, "M16", 18, 13],
      125: [255, 210, 8, "M16", 18, 14],
      150: [280, 235, 8, "M20", 22, 17],
      200: [335, 292, 8, "M20", 22, 19],
      250: [405, 356, 12, "M20", 22, 22],
      300: [455, 406, 12, "M24", 26, 25],
    },
  },
  P: {
    name: "AS 4087 PN16",
    short: "PN16",
    confirm: [125],
    rows: {
      50: [150, 114, 4, "M16", 18, 10],
      65: [165, 127, 4, "M16", 18, 10],
      80: [185, 146, 4, "M16", 18, 10],
      100: [215, 178, 4, "M16", 18, 13],
      125: [255, 210, 8, "M16", 18, 14],
      150: [280, 235, 8, "M16", 18, 13],
      200: [335, 292, 8, "M16", 18, 19],
      250: [405, 356, 8, "M20", 22, 19],
      300: [455, 406, 12, "M20", 22, 23],
    },
  },
  X: { name: "Plain end", short: "Plain", rows: null },
};

const MAX_LEN = 6000,
  DENSITY = 7.98e-6; // kg per mm³ (316)

function flangeOf(code, dn) {
  const f = FLANGES[code];
  if (!f || !f.rows) return null;
  const [D, pcd, n, bolt, hole, t] = f.rows[dn];
  return {
    code,
    name: f.name,
    short: f.short,
    D,
    pcd,
    n,
    bolt,
    hole,
    t,
    confirm: !!(f.confirm && f.confirm.includes(dn)),
  };
}

// ---------- Off-takes ----------
// Threaded half sockets: BSP size -> [OD, height above pipe, thread major Ø]  (PROVISIONAL: check against supplier data)
const SOCKETS = {
  15: [28, 22, 20.96],
  20: [35, 24, 26.44],
  25: [44, 28, 33.25],
  32: [54, 30, 41.91],
  40: [60, 32, 47.8],
  50: [75, 36, 59.61],
};
const SOCKET_SIZES = Object.keys(SOCKETS).map(Number);
const CLOCKS = [12, 3, 6, 9]; // viewed from End A looking towards End B
const MAX_OT = 4;
const clockAngle = (k) =>
  ({ 12: 0, 3: Math.PI / 2, 6: Math.PI, 9: Math.PI * 1.5 })[k];
const socketsFor = (dn) =>
  SOCKET_SIZES.filter((s) => SOCKETS[s][0] <= PIPE[dn][0]);
const branchesFor = (dn) => SIZES.filter((s) => s < dn); // flanged branches: DN50 up to one size below the main pipe
const ceil10 = (v) => Math.ceil(v / 10) * 10;

// geometry of one off-take on a given main pipe: w = width along the main pipe, top = centreline-to-face height
function otGeom(o, dn) {
  const R = PIPE[dn][0] / 2;
  if (o.t === "S") {
    const [sod, sh, thr] = SOCKETS[o.s];
    const r0 = Math.sqrt(Math.max(0, R * R - (sod / 2) ** 2));
    return { w: sod, r0, top: R + sh, bore: thr, sod };
  }
  const [bod, bwt] = PIPE[o.s];
  const f = flangeOf(o.f, o.s);
  const r0 = Math.sqrt(Math.max(0, R * R - (bod / 2) ** 2));
  return { w: bod, r0, top: o.h, bod, bid: bod - 2 * bwt, bwt, f, flW: f.D };
}

function minLength(dn, a, b, ot = []) {
  const fa = flangeOf(a, dn),
    fb = flangeOf(b, dn),
    t = (fa ? fa.t : 0) + (fb ? fb.t : 0);
  // at least 100 mm bare pipe between flanges; each off-take needs 50 mm clear of each flange
  const need = ot.reduce(
    (m, o) => Math.max(m, t + 100 + otGeom(o, dn).w),
    t + 100,
  );
  return ceil10(need);
}

function normalise(c) {
  const dn = SIZES.includes(+c.dn) ? +c.dn : 150;
  const a = FLANGES[c.a] ? c.a : "E",
    b = FLANGES[c.b] ? c.b : "E";
  const notes = [];
  const ot = (Array.isArray(c.ot) ? c.ot : []).slice(0, MAX_OT).map((o) => {
    let t = o.t === "F" ? "F" : "S";
    let s = +o.s;
    if (t === "F" && !branchesFor(dn).length) {
      notes.push(
        `Flanged branches need a main pipe of DN65 or larger, so this off-take is now a BSP socket.`,
      );
      t = "S";
      s = 25;
    }
    if (t === "S") {
      const ok = socketsFor(dn);
      if (!ok.includes(s)) {
        const was = s;
        s = ok.filter((v) => v <= s).pop() || ok[0];
        if (SOCKETS[was])
          notes.push(
            `${was} BSP is too big for DN${dn} pipe, so ${s} BSP is used.`,
          );
      }
    } else {
      const ok = branchesFor(dn);
      if (!SIZES.includes(s)) s = 50;
      if (s >= dn) {
        const top = ok[ok.length - 1];
        notes.push(
          `A flanged branch can be at most one size below the pipe, so DN${top} is used.`,
        );
        s = top;
      }
    }
    const f = t === "F" ? (o.f === "P" ? "P" : "E") : undefined;
    const k = CLOCKS.includes(+o.k) ? +o.k : 12;
    return { t, s, f, k, p: Math.round(+o.p || 0), h: Math.round(+o.h || 0) };
  });
  const min = minLength(dn, a, b, ot);
  let len = Math.round(+c.len || 600);
  const note =
    len < min
      ? `Minimum length for this size, flanges and off-takes is ${min} mm.`
      : len > MAX_LEN
        ? `Maximum length is ${MAX_LEN} mm (one pipe length).`
        : "";
  len = Math.min(MAX_LEN, Math.max(min, len));
  const fa = flangeOf(a, dn),
    fb = flangeOf(b, dn),
    tA = fa ? fa.t : 0,
    tB = fb ? fb.t : 0,
    R = PIPE[dn][0] / 2;
  ot.forEach((o, i) => {
    const g = otGeom(o, dn);
    const pmin = Math.ceil(tA + 50 + g.w / 2),
      pmax = Math.floor(len - tB - 50 - g.w / 2);
    if (!o.p) o.p = ceil10(len / 2);
    if (o.p < pmin || o.p > pmax) {
      notes.push(
        `Off-take ${i + 1}: position must be between ${pmin} and ${pmax} mm from End A.`,
      );
      o.p = Math.min(pmax, Math.max(pmin, o.p));
    }
    if (o.t === "F") {
      const bf = flangeOf(o.f, o.s);
      let hmin = ceil10(R + bf.t + 50);
      // the branch flange must clear the main end flanges
      [
        [fa, tA / 2],
        [fb, len - tB / 2],
      ].forEach(([mf, xm]) => {
        if (mf && Math.abs(o.p - xm) < bf.D / 2 + mf.t / 2 + 10)
          hmin = Math.max(hmin, ceil10(mf.D / 2 + bf.t + 10));
      });
      if (!o.h) o.h = Math.max(hmin, ceil10(R + 150));
      if (o.h < hmin) {
        notes.push(
          `Off-take ${i + 1}: height must be at least ${hmin} mm so the branch flange clears.`,
        );
        o.h = hmin;
      }
      if (o.h > 1500) {
        notes.push(`Off-take ${i + 1}: maximum height is 1500 mm.`);
        o.h = 1500;
      }
    } else o.h = 0;
  });
  // off-takes at the same clock position must not overlap
  ot.forEach((o, i) =>
    ot.slice(i + 1).forEach((q, j) => {
      if (o.k !== q.k) return;
      const go = otGeom(o, dn),
        gq = otGeom(q, dn);
      const wo = o.t === "F" ? go.flW : go.w,
        wq = q.t === "F" ? gq.flW : gq.w;
      if (Math.abs(o.p - q.p) < (wo + wq) / 2 + 20)
        notes.push(
          `Off-takes ${i + 1} and ${i + j + 2} overlap. Move one along the pipe or to another clock position.`,
        );
    }),
  );
  const unconfirmed = [
    fa,
    fb,
    ...ot.filter((o) => o.t === "F").map((o) => flangeOf(o.f, o.s)),
  ].some((f) => f && f.confirm);
  if (unconfirmed)
    notes.push(
      "AS 4087 PN16 DN125 flange thickness is to be confirmed by Hydromet when quoting.",
    );
  return { dn, a, b, len, ot, min, note, notes };
}

function describe(c) {
  const [od, wt] = PIPE[c.dn];
  const fa = flangeOf(c.a, c.dn),
    fb = flangeOf(c.b, c.dn);
  const id = od - 2 * wt;
  const ring = (D, d, l) => (Math.PI / 4) * (D * D - d * d) * l * DENSITY;
  const fm = (f, bore) =>
    f
      ? ((Math.PI / 4) * (f.D * f.D - bore * bore) -
          ((f.n * Math.PI) / 4) * f.hole * f.hole) *
        f.t *
        DENSITY
      : 0;
  const ot = (c.ot || []).map((o) => ({ ...o, g: otGeom(o, c.dn) }));
  const otMass = ot.reduce(
    (m, o) =>
      m +
      (o.t === "S"
        ? ring(o.g.sod, o.g.bore, SOCKETS[o.s][1] + od / 2 - o.g.r0)
        : ring(o.g.bod, o.g.bid, o.h - o.g.f.t - o.g.r0) + fm(o.g.f, o.g.bod)),
    0,
  );
  return {
    od,
    wt,
    id,
    fa,
    fb,
    ot,
    mass: ring(od, id, c.len) + fm(fa, od) + fm(fb, od) + otMass,
    code: codeOf(c),
    key: keyOf(c),
    base: baseCode(c),
  };
}

// Customer-facing code, e.g. SXTHIMBLE150X1200TE-P16 (TE = AS 2129 Table E, P16 = AS 4087 PN16, PL = plain end)
// Off-takes are appended: -S25P600C12 (25 BSP socket, 600 from End A, 12 o'clock), -F80TEP900C3H250 (DN80 Table E branch, 900 from End A, 3 o'clock, 250 centre to face)
const END_CODE = { E: "TE", P: "P16", X: "PL" },
  CODE_END = { TE: "E", P16: "P", PL: "X" };
const baseCode = (c) =>
  `SXTHIMBLE${c.dn}X${c.len}${END_CODE[c.a]}-${END_CODE[c.b]}`;
const otCode = (o) =>
  o.t === "S"
    ? `S${o.s}P${o.p}C${o.k}`
    : `F${o.s}${END_CODE[o.f]}P${o.p}C${o.k}H${o.h}`;
const codeOf = (c) => [baseCode(c), ...(c.ot || []).map(otCode)].join("-");
const keyOf = codeOf;
function parseCode(s) {
  s = String(s).trim().toUpperCase().replace(/\s+/g, "");
  let m =
    /^SXTHIMBLE(\d{2,3})X(\d{2,4})(TE|P16|PL)-(TE|P16|PL)((?:-[A-Z0-9]+)*)$/.exec(
      s,
    );
  if (m) {
    const ot = [];
    for (const tok of m[5].split("-").filter(Boolean)) {
      let q = /^S(\d{2})P(\d{1,4})C(\d{1,2})$/.exec(tok);
      if (q) {
        ot.push({ t: "S", s: +q[1], p: +q[2], k: +q[3] });
        continue;
      }
      q = /^F(\d{2,3})(TE|P16)P(\d{1,4})C(\d{1,2})H(\d{2,4})$/.exec(tok);
      if (q) {
        ot.push({
          t: "F",
          s: +q[1],
          f: CODE_END[q[2]],
          p: +q[3],
          k: +q[4],
          h: +q[5],
        });
        continue;
      }
      return null;
    }
    return { dn: +m[1], len: +m[2], a: CODE_END[m[3]], b: CODE_END[m[4]], ot };
  }
  m = /^THM-(\d{2,3})-([EPX])([EPX])-(\d{2,4})$/.exec(s); // older links
  return m ? { dn: +m[1], a: m[2], b: m[3], len: +m[4], ot: [] } : null;
}
const endText = (f) =>
  f
    ? `${f.name} slip-on, ${f.n} × Ø${f.hole} holes (${f.bolt}) on ${f.pcd} PCD, ${f.t} thk${f.confirm ? " (thickness to be confirmed)" : ""}`
    : "Plain end, square cut";
const otText = (o) =>
  o.t === "S"
    ? `${o.s} BSP threaded socket, ${o.p} mm from End A, ${o.k} o'clock`
    : `DN${o.s} flanged branch, ${FLANGES[o.f].name}, ${o.p} mm from End A, ${o.k} o'clock, ${o.h} mm centre to face${flangeOf(o.f, o.s).confirm ? " (flange thickness to be confirmed)" : ""}`;

// ---------- Drawing (shared by DXF and SVG) ----------
function drawing(c, dateStr) {
  const d = describe(c),
    { od, id, fa, fb } = d,
    L = c.len,
    OT = d.ot;
  const R = od / 2,
    r = id / 2;
  const Dmax = Math.max(od, fa ? fa.D : 0, fb ? fb.D : 0);
  const reach = (k) =>
    OT.filter((o) => o.k === k).reduce((m, o) => Math.max(m, o.g.top), 0);
  const upX = Math.max(Dmax / 2, reach(12)),
    dnX = Math.max(Dmax / 2, reach(6));
  const extentW = L + 2.4 * Math.max(Dmax, reach(3) * 2, reach(9) * 2);
  const th = Math.max(5, Math.round(extentW / 140));
  const gap = Math.max(Dmax * 0.6, th * 7);
  let bb = [Infinity, Infinity, -Infinity, -Infinity];
  const grow = (x, y) => {
    bb = [
      Math.min(bb[0], x),
      Math.min(bb[1], y),
      Math.max(bb[2], x),
      Math.max(bb[3], y),
    ];
  };

  const ents = [];
  const line = (x1, y1, x2, y2, layer = "OUTLINE") => {
    ents.push(["LINE", layer, x1, y1, x2, y2]);
    grow(x1, y1);
    grow(x2, y2);
  };
  const circle = (x, y, rad, layer = "OUTLINE") => {
    ents.push(["CIRCLE", layer, x, y, rad]);
    grow(x - rad, y - rad);
    grow(x + rad, y + rad);
  };
  const poly = (pts, closed, layer = "OUTLINE") => {
    if (pts.length < 2) return;
    ents.push(["POLY", layer, pts, closed]);
    pts.forEach((p) => grow(p[0], p[1]));
  };
  const text = (x, y, h, s, align = "L", layer = "TEXT", rot = 0) => {
    ents.push(["TEXT", layer, x, y, h, s, align, rot]);
    if (rot) {
      const w = s.length * h * 0.75;
      grow(x - h * 1.2, y - w / 2);
      grow(x + h * 0.2, y + w / 2);
      return;
    }
    const w = s.length * h * 0.75,
      x0 = align === "C" ? x - w / 2 : align === "R" ? x - w : x;
    grow(x0, y);
    grow(x0 + w, y + h);
  };
  const rect = (x1, y1, x2, y2, layer = "OUTLINE") =>
    poly(
      [
        [x1, y1],
        [x2, y1],
        [x2, y2],
        [x1, y2],
      ],
      true,
      layer,
    );
  const arrow = (x, y, ang) => {
    const a = th * 0.9,
      s = 0.3;
    line(x, y, x + a * Math.cos(ang + s), y + a * Math.sin(ang + s), "DIM");
    line(x, y, x + a * Math.cos(ang - s), y + a * Math.sin(ang - s), "DIM");
  };
  const hdim = (x1, x2, yRef, yDim, label) => {
    const o = Math.sign(yDim - yRef) * th * 0.6;
    line(x1, yRef + o * 0.3, x1, yDim + o, "DIM");
    line(x2, yRef + o * 0.3, x2, yDim + o, "DIM");
    line(x1, yDim, x2, yDim, "DIM");
    arrow(x1, yDim, 0);
    arrow(x2, yDim, Math.PI);
    text((x1 + x2) / 2, yDim + th * 0.5, th, label, "C", "DIM");
  };
  const vdim = (y1, y2, xRef, xDim, label) => {
    const o = Math.sign(xDim - xRef) * th * 0.6;
    line(xRef + o * 0.3, y1, xDim + o, y1, "DIM");
    line(xRef + o * 0.3, y2, xDim + o, y2, "DIM");
    line(xDim, y1, xDim, y2, "DIM");
    arrow(xDim, y1, Math.PI / 2);
    arrow(xDim, y2, -Math.PI / 2);
    text(xDim - th * 0.4, (y1 + y2) / 2, th, label, "C", "DIM", 90);
  };
  const holeAngles = (f) =>
    Array.from(
      { length: f.n },
      (_, i) => Math.PI / f.n + (2 * Math.PI * i) / f.n,
    );
  // split a segment where it crosses a circle; returns [[x1,y1,x2,y2,inside],...]
  const splitCircle = (x1, y1, x2, y2, cx, cy, rc) => {
    const dx = x2 - x1,
      dy = y2 - y1,
      fx = x1 - cx,
      fy = y1 - cy;
    const A = dx * dx + dy * dy,
      B = 2 * (fx * dx + fy * dy),
      C = fx * fx + fy * fy - rc * rc,
      disc = B * B - 4 * A * C;
    const ts = [0, 1];
    if (A > 0 && disc > 0) {
      const s = Math.sqrt(disc);
      [(-B - s) / (2 * A), (-B + s) / (2 * A)].forEach((t) => {
        if (t > 1e-6 && t < 1 - 1e-6) ts.push(t);
      });
    }
    ts.sort((p, q) => p - q);
    const out = [];
    for (let i = 0; i < ts.length - 1; i++) {
      const tm = (ts[i] + ts[i + 1]) / 2,
        mx = x1 + dx * tm - cx,
        my = y1 + dy * tm - cy;
      out.push([
        x1 + dx * ts[i],
        y1 + dy * ts[i],
        x1 + dx * ts[i + 1],
        y1 + dy * ts[i + 1],
        mx * mx + my * my < rc * rc,
      ]);
    }
    return out;
  };
  // line with gaps: draws [x1,x2] at y minus gap intervals
  const gapLine = (x1, x2, y, gaps, layer) => {
    let segs = [[x1, x2]];
    gaps.forEach(([g1, g2]) => {
      segs = segs.flatMap(([a, b]) => {
        const o = [];
        if (g1 > a) o.push([a, Math.min(b, g1)]);
        if (g2 < b) o.push([Math.max(a, g2), b]);
        return o.filter(([p, q]) => q - p > 0.01);
      });
    });
    segs.forEach(([a, b]) => line(a, y, b, y, layer));
  };

  // ---- FRONT VIEW: axis along X, y up, z towards the viewer (3 o'clock), centred on y = 0
  const tA = fa ? fa.t : 0,
    tB = fb ? fb.t : 0;
  const gapsTop = [],
    gapsBot = [];
  OT.forEach((o) => {
    const hw = o.g.w / 2;
    if (o.k === 12) gapsTop.push([o.p - hw, o.p + hw]);
    if (o.k === 6) gapsBot.push([o.p - hw, o.p + hw]);
    if (o.k === 3 && o.t === "F" && o.g.flW / 2 > R) {
      const e = Math.sqrt((o.g.flW / 2) ** 2 - R * R);
      gapsTop.push([o.p - e, o.p + e]);
      gapsBot.push([o.p - e, o.p + e]);
    }
  });
  gapLine(tA, L - tB, R, gapsTop);
  gapLine(tA, L - tB, -R, gapsBot);
  if (!fa) line(0, -R, 0, R);
  if (!fb) line(L, -R, L, R);
  const frontFlange = (f, x0) => {
    rect(x0, -f.D / 2, x0 + f.t, f.D / 2);
    line(x0, R, x0 + f.t, R, "HIDDEN");
    line(x0, -R, x0 + f.t, -R, "HIDDEN");
    const ys = [
      ...new Set(
        holeAngles(f).map((t) => ((f.pcd / 2) * Math.cos(t)).toFixed(3)),
      ),
    ].map(Number);
    ys.forEach((yc) => {
      line(x0, yc + f.hole / 2, x0 + f.t, yc + f.hole / 2, "HIDDEN");
      line(x0, yc - f.hole / 2, x0 + f.t, yc - f.hole / 2, "HIDDEN");
    });
  };
  const yLow = -dnX;
  const tdim = (x0, t, left) => {
    const y = yLow - th * 0.9;
    line(x0, y, x0 + t, y, "DIM");
    arrow(x0, y, 0);
    arrow(x0 + t, y, Math.PI);
    line(x0, -Dmax / 2 + th * 0.2, x0, y - th * 0.4, "DIM");
    line(x0 + t, -Dmax / 2 + th * 0.2, x0 + t, y - th * 0.4, "DIM");
    text(
      left ? x0 - th * 0.5 : x0 + t + th * 0.5,
      y - th * 0.35,
      th * 0.8,
      `${t} THK`,
      left ? "R" : "L",
      "DIM",
    );
  };
  if (fa) tdim(0, fa.t, true);
  if (fb) tdim(L - fb.t, fb.t, false);
  if (fa) frontFlange(fa, 0);
  if (fb) frontFlange(fb, L - fb.t);
  line(0, r, L, r, "HIDDEN");
  line(0, -r, L, -r, "HIDDEN");
  line(-th * 2, 0, L + th * 2, 0, "CENTRE");
  hdim(0, L, yLow, yLow - th * 4.2, `${L} F/F`);
  {
    // pipe size callout placed clear of off-takes
    const busy = OT.map((o) => [
      o.p - (o.g.flW || o.g.w) / 2 - th * 12,
      o.p + (o.g.flW || o.g.w) / 2 + th,
    ]);
    let xm = (tA + L - tB) / 2;
    const free = (x) => busy.every(([a, b]) => x < a || x > b);
    if (!free(xm)) {
      const cands = [tA + th * 3, ...busy.map((b) => b[1] + th)].filter(
        (x) => x < L - tB - th * 14 && free(x),
      );
      if (cands.length) xm = cands[0];
    }
    line(xm, -R, xm, R, "DIM");
    arrow(xm, -R, Math.PI / 2);
    arrow(xm, R, -Math.PI / 2);
    text(
      xm + th * 0.6,
      th * 0.3,
      th * 0.85,
      `Ø${od} OD × ${d.wt.toFixed(2)} WALL`,
      "L",
      "DIM",
    );
    text(
      xm + th * 0.6,
      -th * 1.3,
      th * 0.85,
      `BORE Ø${d.id.toFixed(1)}`,
      "L",
      "DIM",
    );
  }
  // off-takes in the front view
  OT.forEach((o, i) => {
    const g = o.g,
      p = o.p,
      tag = `OT${i + 1}`;
    if (o.k === 12 || o.k === 6) {
      const s = o.k === 12 ? 1 : -1,
        Y = (v) => v * s;
      const hw = g.w / 2;
      // intersection curve with the main pipe
      poly(
        Array.from({ length: 25 }, (_, j) => {
          const ph = -Math.PI / 2 + (Math.PI * j) / 24,
            z = hw * Math.cos(ph);
          return [
            p + hw * Math.sin(ph),
            Y(Math.sqrt(Math.max(0, R * R - z * z))),
          ];
        }),
        false,
      );
      if (o.t === "S") {
        line(p - hw, Y(R), p - hw, Y(g.top));
        line(p + hw, Y(R), p + hw, Y(g.top));
        line(p - hw, Y(g.top), p + hw, Y(g.top));
        line(p - g.bore / 2, Y(g.top), p - g.bore / 2, Y(r), "HIDDEN");
        line(p + g.bore / 2, Y(g.top), p + g.bore / 2, Y(r), "HIDDEN");
      } else {
        const f = g.f,
          yb = g.top - f.t;
        line(p - hw, Y(R), p - hw, Y(yb));
        line(p + hw, Y(R), p + hw, Y(yb));
        rect(p - f.D / 2, Y(yb), p + f.D / 2, Y(g.top));
        line(p - hw, Y(yb), p - hw, Y(g.top), "HIDDEN");
        line(p + hw, Y(yb), p + hw, Y(g.top), "HIDDEN");
        line(p - g.bid / 2, Y(g.top), p - g.bid / 2, Y(r), "HIDDEN");
        line(p + g.bid / 2, Y(g.top), p + g.bid / 2, Y(r), "HIDDEN");
        [
          ...new Set(
            holeAngles(f).map((t) => ((f.pcd / 2) * Math.cos(t)).toFixed(3)),
          ),
        ]
          .map(Number)
          .forEach((xc) => {
            line(
              p + xc - f.hole / 2,
              Y(yb),
              p + xc - f.hole / 2,
              Y(g.top),
              "HIDDEN",
            );
            line(
              p + xc + f.hole / 2,
              Y(yb),
              p + xc + f.hole / 2,
              Y(g.top),
              "HIDDEN",
            );
          });
      }
      line(p, Y(r * 0.2), p, Y(g.top + th * 1.5), "CENTRE");
      const wx = (o.t === "F" ? g.f.D : g.w) / 2;
      vdim(
        0,
        Y(g.top),
        p + wx,
        p + wx + th * 2.5,
        `${o.t === "F" ? g.top : g.top.toFixed(0)}`,
      );
      text(
        p - wx - th * 0.6,
        Y(g.top) - th * 0.4,
        th * 0.85,
        `${tag}  ${o.t === "S" ? o.s + " BSP" : "DN" + o.s + " " + FLANGES[o.f].short.toUpperCase()}`,
        "R",
        "TEXT",
      );
    } else {
      const lay = o.k === 3 ? "OUTLINE" : "HIDDEN";
      if (o.t === "S") {
        circle(p, 0, g.w / 2, lay);
        circle(p, 0, g.bore / 2, lay);
      } else {
        const f = g.f;
        circle(p, 0, f.D / 2, lay);
        circle(p, 0, f.pcd / 2, "CENTRE");
        circle(p, 0, g.w / 2, lay);
        circle(p, 0, g.bid / 2, lay);
        holeAngles(f).forEach((t) =>
          circle(
            p + (f.pcd / 2) * Math.cos(t),
            (f.pcd / 2) * Math.sin(t),
            f.hole / 2,
            lay,
          ),
        );
      }
      const rr = (o.t === "F" ? g.f.D : g.w) / 2;
      line(p, -rr - th, p, rr + th, "CENTRE");
      text(
        p + rr * 0.72 + th * 0.3,
        rr * 0.72 + th * 0.3,
        th * 0.85,
        `${tag}  ${o.t === "S" ? o.s + " BSP" : "DN" + o.s + " " + FLANGES[o.f].short.toUpperCase()}  ${o.k} O'CLOCK`,
        "L",
        "TEXT",
      );
    }
  });
  // position dimensions from End A, stacked above the front view
  OT.slice()
    .sort((p, q) => p.p - q.p)
    .forEach((o, j) => {
      hdim(0, o.p, upX, upX + th * (2.6 + j * 2.2), `${o.p}`);
    });
  const yTitle = upX + th * (2.6 + OT.length * 2.2) + th * 0.8;
  text(L / 2, yTitle, th * 1.3, "FRONT VIEW", "C");
  text(0, Dmax / 2 + th * 0.5, th * 0.8, "END A", "L");
  text(L, Dmax / 2 + th * 0.5, th * 0.8, "END B", "R");

  // ---- END VIEWS (third angle: view of End B to the right, End A to the left)
  // From End B the 3 o'clock side (+z) appears on the left; from End A on the right.
  const endView = (f, cx, label, fromB) => {
    const big = f ? f.D / 2 : R;
    // off-takes seen end-on from this end; hidden where behind the end flange or pipe
    OT.forEach((o) => {
      const g = o.g,
        th0 = clockAngle(o.k),
        sx = fromB ? -Math.sin(th0) : Math.sin(th0),
        sy = Math.cos(th0);
      const ux = sx,
        uy = sy,
        vx = -uy,
        vy = ux; // u radial, v across
      const P2 = (a, b) => [cx + ux * a + vx * b, uy * a + vy * b];
      const segs = [];
      const seg = (a1, b1, a2, b2) => segs.push([...P2(a1, b1), ...P2(a2, b2)]);
      if (o.t === "S") {
        const hw = g.w / 2;
        seg(g.r0, -hw, g.top, -hw);
        seg(g.r0, hw, g.top, hw);
        seg(g.top, -hw, g.top, hw);
      } else {
        const hw = g.w / 2,
          fr = g.f.D / 2,
          yb = g.top - g.f.t;
        seg(g.r0, -hw, yb, -hw);
        seg(g.r0, hw, yb, hw);
        seg(yb, -fr, yb, fr);
        seg(g.top, -fr, g.top, fr);
        seg(yb, -fr, g.top, -fr);
        seg(yb, fr, g.top, fr);
      }
      segs.forEach(([x1, y1, x2, y2]) =>
        splitCircle(x1, y1, x2, y2, cx, 0, big).forEach(
          ([a1, b1, a2, b2, inside]) =>
            line(a1, b1, a2, b2, inside ? "HIDDEN" : "OUTLINE"),
        ),
      );
    });
    if (f) {
      circle(cx, 0, f.D / 2);
      circle(cx, 0, f.pcd / 2, "CENTRE");
      holeAngles(f).forEach((t) =>
        circle(
          cx + (f.pcd / 2) * Math.sin(t),
          (f.pcd / 2) * Math.cos(t),
          f.hole / 2,
        ),
      );
    }
    circle(cx, 0, R);
    circle(cx, 0, r);
    const reachX = Math.max(
      big,
      ...OT.filter((o) => o.k === 3 || o.k === 9).map((o) => o.g.top),
    );
    const low = Math.max(big, reach(6)),
      high = Math.max(big, reach(12));
    {
      const xd = cx + reachX + th * 2.5;
      vdim(-big, big, cx + big * 0.3, xd, `Ø${f ? f.D : od}`);
    }
    if (f) {
      text(
        cx,
        -low - th * 2.2,
        th * 0.85,
        `${f.n} × Ø${f.hole} HOLES ON ${f.pcd} PCD`,
        "C",
      );
      text(
        cx,
        -low - th * 3.6,
        th * 0.85,
        `${f.name.toUpperCase()}, ${f.t} THK`,
        "C",
      );
    } else text(cx, -low - th * 2.2, th * 0.85, "PLAIN END", "C");
    line(cx - big - th, 0, cx + big + th, 0, "CENTRE");
    line(cx, -big - th, cx, big + th, "CENTRE");
    text(cx, high + th * 1.5, th * 1.3, label, "C");
    return reachX;
  };
  const sideReach = Math.max(reach(3), reach(9));
  const halfB = Math.max((fb ? fb.D : od) / 2, sideReach),
    halfA = Math.max((fa ? fa.D : od) / 2, sideReach);
  endView(fb, L + gap + halfB, "END VIEW B", true);
  if (c.a !== c.b || OT.length)
    endView(fa, -gap - halfA - th * 4, "END VIEW A", false);

  // ---- ISOMETRIC VIEW with hidden-line removal (convex hull occlusion)
  const P = ([x, y, z]) => [
    (x - z) / Math.SQRT2,
    (2 * y - x - z) / Math.sqrt(6),
  ];
  const VIEW = [1 / Math.sqrt(3), 1 / Math.sqrt(3), 1 / Math.sqrt(3)]; // towards the viewer
  const dot = (a, b) => a[0] * b[0] + a[1] * b[1] + a[2] * b[2];
  const add = (a, b, k = 1) => [
    a[0] + b[0] * k,
    a[1] + b[1] * k,
    a[2] + b[2] * k,
  ];
  const N = 96;
  const basis = (u) =>
    Math.abs(u[0]) > 0.9
      ? [
          [0, 1, 0],
          [0, 0, 1],
        ]
      : [
          [1, 0, 0],
          [0, u[2], -u[1]],
        ];
  const circ3 = (c0, u, rad, off = [0, 0]) => {
    const [e1, e2] = basis(u);
    const cc = add(add(c0, e1, off[0]), e2, off[1]);
    return Array.from({ length: N }, (_, i) => {
      const t = (2 * Math.PI * i) / N;
      return P(add(add(cc, e1, rad * Math.cos(t)), e2, rad * Math.sin(t)));
    });
  };
  const hull = (pts) => {
    const p = pts
      .map((q, i) => [q[0], q[1], i])
      .sort((a, b) => a[0] - b[0] || a[1] - b[1]);
    const cr = (o, a, b) =>
      (a[0] - o[0]) * (b[1] - o[1]) - (a[1] - o[1]) * (b[0] - o[0]);
    const lo = [],
      up = [];
    for (const q of p) {
      while (lo.length > 1 && cr(lo[lo.length - 2], lo[lo.length - 1], q) <= 0)
        lo.pop();
      lo.push(q);
    }
    for (const q of p.slice().reverse()) {
      while (up.length > 1 && cr(up[up.length - 2], up[up.length - 1], q) <= 0)
        up.pop();
      up.push(q);
    }
    return lo.slice(0, -1).concat(up.slice(0, -1)); // CCW
  };
  // a solid is a cylinder from c0 to c1 (axis u); feats(face centre, u) -> extra circles drawn on the visible end face
  const cyl = (c0, c1, rad, feats, faceOK = [true, true]) => {
    const u0 = [c1[0] - c0[0], c1[1] - c0[1], c1[2] - c0[2]],
      len = Math.hypot(...u0),
      u = u0.map((v) => v / len);
    const visEnd = dot(u, VIEW) > 1e-9 ? 1 : 0;
    const vis = visEnd ? c1 : c0,
      oth = visEnd ? c0 : c1;
    const visE = circ3(vis, u, rad),
      othE = circ3(oth, u, rad);
    const h = hull(othE.concat(visE));
    return {
      h,
      visE,
      onHull: new Set(h.filter((q) => q[2] >= N).map((q) => q[2] - N)),
      feats: faceOK[visEnd] && feats ? feats(vis, u) : [],
      drawFace: faceOK[visEnd],
      depth: dot(
        [(c0[0] + c1[0]) / 2, (c0[1] + c1[1]) / 2, (c0[2] + c1[2]) / 2],
        VIEW,
      ),
    };
  };
  const flangeFeats = (f, boreR, pipeR) => (cc, u) => [
    circ3(cc, u, pipeR),
    ...(boreR ? [circ3(cc, u, boreR)] : []),
    ...holeAngles(f).map((t) =>
      circ3(cc, u, f.hole / 2, [
        (f.pcd / 2) * Math.cos(t),
        (f.pcd / 2) * Math.sin(t),
      ]),
    ),
  ];
  const X = [1, 0, 0];
  const front = [],
    back = [];
  OT.forEach((o) => {
    const g = o.g,
      a = clockAngle(o.k),
      u = [0, Math.cos(a), Math.sin(a)],
      base = [o.p, 0, 0];
    const list = dot(u, VIEW) > 0 ? front : back;
    const parts = [];
    if (o.t === "S")
      parts.push(
        cyl(
          add(base, u, g.r0),
          add(base, u, g.top),
          g.w / 2,
          (cc, uu) => [circ3(cc, uu, g.bore / 2)],
          [false, true],
        ),
      );
    else {
      parts.push(
        cyl(add(base, u, g.r0), add(base, u, g.top - g.f.t), g.w / 2, null, [
          false,
          false,
        ]),
      );
      parts.push(
        cyl(add(base, u, g.top - g.f.t), add(base, u, g.top), g.f.D / 2, null, [
          true,
          true,
        ]),
      );
      const fl = parts[1];
      fl.feats = fl.drawFace
        ? (dot(u, VIEW) > 0
            ? flangeFeats(g.f, g.bid / 2, g.w / 2)
            : flangeFeats(g.f, 0, g.w / 2))(
            dot(u, VIEW) > 0
              ? add(base, u, g.top)
              : add(base, u, g.top - g.f.t),
            u,
          )
        : [];
    }
    list.push(...parts);
  });
  front.sort((p, q) => p.depth - q.depth);
  back.sort((p, q) => p.depth - q.depth);
  const solids = [];
  const pipeX0 = fa ? fa.t : 0,
    pipeX1 = fb ? L - fb.t : L;
  if (fa)
    solids.push(cyl([0, 0, 0], [fa.t, 0, 0], fa.D / 2, flangeFeats(fa, r, R)));
  solids.push(...back);
  solids.push(
    cyl(
      [pipeX0, 0, 0],
      [pipeX1, 0, 0],
      R,
      !fb ? (cc, u) => [circ3(cc, u, r)] : null,
    ),
  );
  solids.push(...front);
  if (fb)
    solids.push(
      cyl([L - fb.t, 0, 0], [L, 0, 0], fb.D / 2, flangeFeats(fb, r, R)),
    );
  const insideInterval = (a, b, poly) => {
    // Cyrus–Beck: [tE,tL] of segment inside CCW convex poly, or null
    let tE = 0,
      tL = 1;
    for (let i = 0; i < poly.length; i++) {
      const p0 = poly[i],
        p1 = poly[(i + 1) % poly.length];
      const nx = p1[1] - p0[1],
        ny = -(p1[0] - p0[0]);
      const num = nx * (a[0] - p0[0]) + ny * (a[1] - p0[1]);
      const den = nx * (b[0] - a[0]) + ny * (b[1] - a[1]);
      if (Math.abs(den) < 1e-12) {
        if (num > -1e-9) return null;
        continue;
      }
      const t = -num / den;
      if (den < 0) tE = Math.max(tE, t);
      else tL = Math.min(tL, t);
      if (tE >= tL) return null;
    }
    return [tE, tL];
  };
  const isoSegs = [];
  const addVisible = (a, b, occluders, layer = "OUTLINE") => {
    let vis = [[0, 1]];
    for (const o of occluders) {
      const iv = insideInterval(a, b, o);
      if (!iv) continue;
      vis = vis.flatMap(([s, e]) => {
        const res = [];
        if (iv[0] > s) res.push([s, Math.min(e, iv[0])]);
        if (iv[1] < e) res.push([Math.max(s, iv[1]), e]);
        return res.filter(([p, q]) => q - p > 1e-6);
      });
      if (!vis.length) return;
    }
    vis.forEach(([s, e]) =>
      isoSegs.push([
        a[0] + (b[0] - a[0]) * s,
        a[1] + (b[1] - a[1]) * s,
        a[0] + (b[0] - a[0]) * e,
        a[1] + (b[1] - a[1]) * e,
        layer,
      ]),
    );
  };
  const ring = (pts, occ, skip) =>
    pts.forEach((p, i) => {
      const j = (i + 1) % pts.length;
      if (skip && skip.has(i) && skip.has(j)) return;
      addVisible(p, pts[j], occ);
    });
  solids.forEach((s, k) => {
    const occ = solids.slice(k + 1).map((o) => o.h);
    s.h.forEach((p, i) => addVisible(p, s.h[(i + 1) % s.h.length], occ));
    if (s.drawFace !== false) ring(s.visE, occ, s.onHull);
    s.feats.forEach((e) => ring(e, occ));
  });
  // place iso view below the front view
  let ib = [Infinity, Infinity, -Infinity, -Infinity];
  isoSegs.forEach(([x1, y1, x2, y2]) => {
    ib = [
      Math.min(ib[0], x1, x2),
      Math.min(ib[1], y1, y2),
      Math.max(ib[2], x1, x2),
      Math.max(ib[3], y1, y2),
    ];
  });
  const frontBottom = yLow - th * 7;
  const ox = L / 2 - (ib[0] + ib[2]) / 2,
    oy = frontBottom - gap - th * 2 - ib[3];
  isoSegs.forEach(([x1, y1, x2, y2, layer]) =>
    line(x1 + ox, y1 + oy, x2 + ox, y2 + oy, layer),
  );
  text(L / 2, ib[1] + oy - th * 2.5, th * 1.3, "ISOMETRIC VIEW", "C");

  // ---- BORDER + TITLE BLOCK
  const m = th * 3;
  const [bx0, by0, bx1, by1] = [bb[0] - m, bb[1] - m, bb[2] + m, bb[3] + m];
  const rows = [
    ["HYDROMET  —  FLANGED THIMBLE", 1.4],
    [`DN${c.dn} × ${L} FACE TO FACE      CODE ${d.base}`, 1],
    ...(OT.length ? [[`DESIGN CODE ${d.code}`, 0.8]] : []),
    [`PIPE: 316 STAINLESS SCH10S  Ø${od} × ${d.wt.toFixed(2)} WALL`, 0.85],
    [`END A: ${endText(fa).toUpperCase()}`, 0.85],
    [`END B: ${endText(fb).toUpperCase()}`, 0.85],
    ...OT.map((o, i) => [`OT${i + 1}: ${otText(o).toUpperCase()}`, 0.85]),
    [
      `APPROX. MASS ${d.mass.toFixed(1)} kg     ALL DIMENSIONS IN mm     THIRD ANGLE PROJECTION     CLOCK POSITIONS VIEWED FROM END A     ${dateStr}`,
      0.75,
    ],
    [
      "FOR QUOTATION PURPOSES ONLY — NOT FOR CONSTRUCTION. FINAL DRAWING ISSUED WITH ORDER ACKNOWLEDGEMENT.",
      0.75,
    ],
  ];
  const tbH = th * (rows.length * 1.65 + 1.6),
    tbW = Math.max(th * 78, (bx1 - bx0) * 0.55);
  const y0 = by0 - tbH;
  rect(bx0, y0, bx1, by1, "BORDER");
  const tx = bx1 - tbW;
  rect(tx, y0, bx1, by0, "BORDER");
  let ty = by0 - th * 2.2;
  rows.forEach(([s, k]) => {
    text(tx + th, ty, th * k, s, "L");
    ty -= th * 1.65;
  });

  return { ents, box: [bx0, y0, bx1, by1], th };
}

function buildDXF(c, dateStr) {
  const {
    ents,
    box: [bx0, y0, bx1, by1],
    th,
  } = drawing(c, dateStr);
  const out = [];
  const g = (code, v) => out.push(String(code), String(v));
  const f4 = (v) => (Math.round(v * 1e4) / 1e4).toString();
  g(0, "SECTION");
  g(2, "HEADER");
  g(9, "$ACADVER");
  g(1, "AC1009");
  g(9, "$INSUNITS");
  g(70, 4);
  g(9, "$LTSCALE");
  g(40, f4(Math.max(1, th / 2.5)));
  g(9, "$EXTMIN");
  g(10, f4(bx0));
  g(20, f4(y0));
  g(30, 0);
  g(9, "$EXTMAX");
  g(10, f4(bx1));
  g(20, f4(by1));
  g(30, 0);
  g(0, "ENDSEC");
  g(0, "SECTION");
  g(2, "TABLES");
  const ltypes = [
    ["CONTINUOUS", "Solid line", []],
    ["DASHED", "__ __ __", [6, -3]],
    ["CENTER", "____ _ ____", [12, -3, 3, -3]],
  ];
  g(0, "TABLE");
  g(2, "LTYPE");
  g(70, ltypes.length);
  ltypes.forEach(([n, desc, pat]) => {
    g(0, "LTYPE");
    g(2, n);
    g(70, 0);
    g(3, desc);
    g(72, 65);
    g(73, pat.length);
    g(40, f4(pat.reduce((s, v) => s + Math.abs(v), 0)));
    pat.forEach((v) => g(49, f4(v)));
  });
  g(0, "ENDTAB");
  const layers = [
    ["OUTLINE", 7, "CONTINUOUS"],
    ["HIDDEN", 8, "DASHED"],
    ["CENTRE", 1, "CENTER"],
    ["DIM", 3, "CONTINUOUS"],
    ["TEXT", 7, "CONTINUOUS"],
    ["BORDER", 5, "CONTINUOUS"],
  ];
  g(0, "TABLE");
  g(2, "LAYER");
  g(70, layers.length);
  layers.forEach(([n, col, lt]) => {
    g(0, "LAYER");
    g(2, n);
    g(70, 0);
    g(62, col);
    g(6, lt);
  });
  g(0, "ENDTAB");
  g(0, "TABLE");
  g(2, "STYLE");
  g(70, 1);
  g(0, "STYLE");
  g(2, "STANDARD");
  g(70, 0);
  g(40, 0);
  g(41, 1);
  g(50, 0);
  g(71, 0);
  g(42, 2.5);
  g(3, "txt");
  g(4, "");
  g(0, "ENDTAB");
  g(0, "ENDSEC");
  g(0, "SECTION");
  g(2, "ENTITIES");
  const clean = (s) =>
    s
      .replace(/Ø/g, "%%c")
      .replace(/×/g, "x")
      .replace(/—/g, "-")
      .replace(/[^\x20-\x7E]/g, "");
  for (const e of ents) {
    const [type, layer] = e;
    if (type === "LINE") {
      g(0, "LINE");
      g(8, layer);
      g(10, f4(e[2]));
      g(20, f4(e[3]));
      g(30, 0);
      g(11, f4(e[4]));
      g(21, f4(e[5]));
      g(31, 0);
    } else if (type === "CIRCLE") {
      g(0, "CIRCLE");
      g(8, layer);
      g(10, f4(e[2]));
      g(20, f4(e[3]));
      g(30, 0);
      g(40, f4(e[4]));
    } else if (type === "POLY") {
      g(0, "POLYLINE");
      g(8, layer);
      g(66, 1);
      g(10, 0);
      g(20, 0);
      g(30, 0);
      g(70, e[3] ? 1 : 0);
      e[2].forEach((p) => {
        g(0, "VERTEX");
        g(8, layer);
        g(10, f4(p[0]));
        g(20, f4(p[1]));
        g(30, 0);
      });
      g(0, "SEQEND");
      g(8, layer);
    } else if (type === "TEXT") {
      const [, , x, y, h, s, al, rot] = e;
      g(0, "TEXT");
      g(8, layer);
      g(10, f4(x));
      g(20, f4(y));
      g(30, 0);
      g(40, f4(h));
      g(1, clean(s));
      if (rot) g(50, rot);
      if (al !== "L") {
        g(72, al === "C" ? 1 : 2);
        g(11, f4(x));
        g(21, f4(y));
        g(31, 0);
      }
    }
  }
  g(0, "ENDSEC");
  g(0, "EOF");
  return out.join("\r\n") + "\r\n";
}

// ---------- SVG of the same drawing (for the spec sheet) ----------
function drawingSVG(c, dateStr) {
  const {
    ents,
    box: [x0, y0, x1, y1],
    th,
  } = drawing(c, dateStr);
  const W = x1 - x0,
    H = y1 - y0,
    f = (v) => Math.round(v * 100) / 100;
  const X = (x) => f(x - x0),
    Y = (y) => f(y1 - y);
  const e = (s) =>
    String(s).replace(
      /[&<>"]/g,
      (ch) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;" })[ch],
    );
  const dash = {
    HIDDEN: `${f(th * 0.9)} ${f(th * 0.45)}`,
    CENTRE: `${f(th * 2.4)} ${f(th * 0.5)} ${f(th * 0.5)} ${f(th * 0.5)}`,
  };
  const parts = [];
  for (const en of ents) {
    const [type, layer] = en;
    const cls = layer.toLowerCase();
    if (type === "LINE")
      parts.push(
        `<line class="${cls}" x1="${X(en[2])}" y1="${Y(en[3])}" x2="${X(en[4])}" y2="${Y(en[5])}"/>`,
      );
    else if (type === "CIRCLE")
      parts.push(
        `<circle class="${cls}" cx="${X(en[2])}" cy="${Y(en[3])}" r="${f(en[4])}"/>`,
      );
    else if (type === "POLY")
      parts.push(
        `<${en[3] ? "polygon" : "polyline"} class="${cls}" points="${en[2].map((p) => X(p[0]) + "," + Y(p[1])).join(" ")}"/>`,
      );
    else if (type === "TEXT") {
      const [, , x, y, h, s, al, rot] = en;
      const anchor = al === "C" ? "middle" : al === "R" ? "end" : "start";
      parts.push(
        `<text class="${cls}" x="${X(x)}" y="${Y(y)}" font-size="${f(h * 1.38)}" text-anchor="${anchor}"${rot ? ` transform="rotate(${-rot} ${X(x)} ${Y(y)})"` : ""}>${e(s)}</text>`,
      );
    }
  }
  return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${f(W)} ${f(H)}" class="dwg" xml:space="preserve">
<style>.dwg line,.dwg circle,.dwg polygon,.dwg polyline{fill:none;stroke:#14181c;stroke-width:1.1;vector-effect:non-scaling-stroke;stroke-linecap:round}
.dwg .hidden{stroke:#6b7680;stroke-width:.7;stroke-dasharray:${dash.HIDDEN}}.dwg .centre{stroke:#b3261e;stroke-width:.6;stroke-dasharray:${dash.CENTRE}}
.dwg .dim{stroke:#0b5fa5;stroke-width:.6}.dwg .border{stroke:#14181c;stroke-width:1.4}
.dwg text{white-space:pre;font-family:Inter,Arial,sans-serif;fill:#14181c;stroke:none}.dwg text.dim{fill:#0b5fa5;stroke:none}</style>
${parts.join("\n")}</svg>`;
}
// ===== Hydromet thimble builder — page logic (runs after core.js) =====
{
  const $ = (id) => document.getElementById(id);
  const esc = (s) =>
    String(s).replace(
      /[&<>"']/g,
      (c) =>
        ({
          "&": "&amp;",
          "<": "&lt;",
          ">": "&gt;",
          '"': "&quot;",
          "'": "&#39;",
        })[c],
    );
  const LOGO =
    "https://hydromet.net.au/wp-content/uploads/2026/04/hydromet-logo-v2.svg";
  const today = () => {
    const d = new Date();
    return `${String(d.getDate()).padStart(2, "0")}/${String(d.getMonth() + 1).padStart(2, "0")}/${d.getFullYear()}`;
  };
  const dlP =
    window.claude && window.claude.use
      ? window.claude.use("downloads").catch(() => null)
      : Promise.resolve(null);

  let cfg = { dn: 150, a: "E", b: "E", len: 600, ot: [] },
    same = true;
  const fromHash = parseCode(decodeURIComponent(location.hash.slice(1)));
  if (fromHash) {
    cfg = fromHash;
    same = cfg.a === cfg.b;
  }

  // ---- controls
  $("htb-dn").innerHTML = SIZES.map(
    (dn) =>
      `<option value="${dn}">DN${dn}  (Ø${PIPE[dn][0]} × ${PIPE[dn][1].toFixed(2)})</option>`,
  ).join("");
  const endOpts = [
    ["E", "AS 2129<br>Table E"],
    ["P", "AS 4087<br>PN16"],
    ["X", "Plain<br>end"],
  ];
  ["a", "b"].forEach((k) => {
    $("htb-" + k).innerHTML = endOpts
      .map(
        ([v, t]) =>
          `<button type="button" data-v="${v}" aria-pressed="false">${t}</button>`,
      )
      .join("");
    $("htb-" + k).addEventListener("click", (e) => {
      const b = e.target.closest("button");
      if (!b || b.disabled) return;
      cfg[k] = b.dataset.v;
      if (same) cfg.b = cfg.a;
      update();
    });
  });
  $("htb-same").checked = same;
  $("htb-same").addEventListener("change", (e) => {
    same = e.target.checked;
    if (same) cfg.b = cfg.a;
    update();
  });
  $("htb-dn").addEventListener("change", (e) => {
    cfg.dn = +e.target.value;
    update();
  });
  let lenT;
  $("htb-len").addEventListener("input", (e) => {
    clearTimeout(lenT);
    lenT = setTimeout(() => {
      cfg.len = +e.target.value;
      update(true);
    }, 500);
  });
  $("htb-len").addEventListener("change", (e) => {
    clearTimeout(lenT);
    cfg.len = +e.target.value;
    update();
  });
  $("htb-len-r").addEventListener("input", (e) => {
    cfg.len = +e.target.value;
    update();
  });
  $("htb-code").addEventListener("change", (e) => {
    const p = parseCode(e.target.value);
    if (!p) {
      $("htb-codenote").textContent =
        "That code isn’t recognised. Codes look like SXTHIMBLE150X1200TE-P16.";
      $("htb-codenote").className = "htb-note warn";
      return;
    }
    cfg = p;
    same = p.a === p.b;
    $("htb-same").checked = same;
    update();
  });
  $("htb-copy").addEventListener("click", async () => {
    try {
      await navigator.clipboard.writeText(codeOf(cfg));
      $("htb-codenote").textContent = "Code copied.";
    } catch {
      $("htb-code").select();
      $("htb-codenote").textContent = "Press Ctrl+C (or ⌘C) to copy.";
    }
    $("htb-codenote").className = "htb-note";
  });

  // ---- off-takes
  const CLOCK_TXT = {
    12: "12 o'clock (top)",
    3: "3 o'clock",
    6: "6 o'clock (bottom)",
    9: "9 o'clock",
  };
  function renderOts() {
    const host = $("htb-ots"),
      act = document.activeElement,
      keep =
        act && host.contains(act)
          ? [act.closest(".htb-ot")?.dataset.i, act.dataset.k]
          : null;
    host.innerHTML = cfg.ot
      .map((o, i) => {
        const sizes =
          o.t === "S"
            ? socketsFor(cfg.dn).map((v) => [v, `${v} BSP`])
            : branchesFor(cfg.dn).map((v) => [v, `DN${v}`]);
        const sel = (k, opts, v) =>
          `<select data-k="${k}">${opts.map(([val, t]) => `<option value="${val}"${String(val) === String(v) ? " selected" : ""}>${t}</option>`).join("")}</select>`;
        return `<div class="htb-ot" data-i="${i}"><div class="htb-othead"><strong>Off-take ${i + 1}</strong><button type="button" data-rm="${i}">Remove</button></div>
<div class="htb-otgrid">
<label>Type ${sel("t", [["S", "BSP socket"], ...(branchesFor(cfg.dn).length ? [["F", "Flanged branch"]] : [])], o.t)}</label>
<label>Size ${sel("s", sizes, o.s)}</label>
${
  o.t === "F"
    ? `<label>Branch flange ${sel(
        "f",
        [
          ["E", "AS 2129 Table E"],
          ["P", "AS 4087 PN16"],
        ],
        o.f,
      )}</label>`
    : ""
}
<label>From End A (mm)<input type="number" inputmode="numeric" step="10" data-k="p" value="${o.p}"></label>
<label${o.t === "F" ? "" : ' class="wide"'}>Clock position ${sel(
          "k",
          CLOCKS.map((k) => [k, CLOCK_TXT[k]]),
          o.k,
        )}</label>
${o.t === "F" ? `<label class="wide">Height, pipe centreline to branch flange face (mm)<input type="number" inputmode="numeric" step="10" data-k="h" value="${o.h}"></label>` : ""}
</div></div>`;
      })
      .join("");
    $("htb-addot").hidden = cfg.ot.length >= MAX_OT;
    if (keep) {
      const el = host.querySelector(
        `.htb-ot[data-i="${keep[0]}"] [data-k="${keep[1]}"]`,
      );
      if (el) el.focus();
    }
  }
  $("htb-ots").addEventListener("change", (e) => {
    const card = e.target.closest(".htb-ot"),
      k = e.target.dataset.k;
    if (!card || !k) return;
    const o = cfg.ot[+card.dataset.i],
      v = e.target.value;
    if (k === "t") {
      o.t = v;
      o.s =
        v === "S"
          ? Math.min(25, socketsFor(cfg.dn).pop())
          : Math.min(80, branchesFor(cfg.dn).pop());
      o.f =
        v === "F"
          ? cfg.a !== "X"
            ? cfg.a
            : cfg.b !== "X"
              ? cfg.b
              : "E"
          : undefined;
      o.h = 0;
    } else if (k === "f") {
      o.f = v;
      o.h = 0;
    } else if (k === "s") {
      o.s = +v;
      if (o.t === "F") o.h = 0;
    } else o[k] = +v;
    update();
  });
  $("htb-ots").addEventListener("click", (e) => {
    const b = e.target.closest("[data-rm]");
    if (!b) return;
    cfg.ot.splice(+b.dataset.rm, 1);
    update();
    $("htb-addot").focus();
  });
  $("htb-addot").addEventListener("click", () => {
    if (cfg.ot.length >= MAX_OT) return;
    const n = cfg.ot.length,
      p = Math.round((cfg.len * (n + 1)) / (n + 2) / 10) * 10;
    cfg.ot.push({
      t: "S",
      s: Math.min(25, socketsFor(cfg.dn).pop()),
      k: 12,
      p,
    });
    update();
    const last = $("htb-ots").lastElementChild;
    if (last) last.querySelector("select").focus();
  });

  function update(keepTyping) {
    const n = normalise(cfg);
    cfg = { dn: n.dn, a: n.a, b: same ? n.a : n.b, len: n.len, ot: n.ot };
    let otNotes = n.notes;
    if (same && cfg.b !== n.b) {
      const m = normalise(cfg);
      cfg.len = m.len;
      cfg.ot = m.ot;
      otNotes = m.notes;
    }
    const d = describe(cfg),
      code = codeOf(cfg);
    $("htb-dn").value = cfg.dn;
    if (!keepTyping || document.activeElement !== $("htb-len"))
      $("htb-len").value = cfg.len;
    const min = minLength(cfg.dn, cfg.a, cfg.b, cfg.ot);
    Object.assign($("htb-len-r"), { min, max: MAX_LEN, value: cfg.len });
    $("htb-len").min = min;
    $("htb-lennote").textContent =
      n.note || `Between ${min} and ${MAX_LEN} mm.`;
    $("htb-lennote").className = n.note ? "htb-note warn" : "htb-note";
    ["a", "b"].forEach((k) =>
      $("htb-" + k)
        .querySelectorAll("button")
        .forEach((b) => {
          b.setAttribute("aria-pressed", String(b.dataset.v === cfg[k]));
          b.disabled = k === "b" && same;
        }),
    );
    $("htb-code").value = code;
    $("htb-codenote").textContent =
      "TE = AS 2129 Table E, P16 = AS 4087 PN16, PL = plain end." +
      (cfg.ot.length ? " Off-takes are added to the end of the code." : "") +
      " Quote this code when you contact us.";
    renderOts();
    const tbc = otNotes.filter((t) => t.startsWith("AS 4087 PN16 DN125"));
    otNotes = otNotes.filter((t) => !tbc.includes(t));
    $("htb-otnote").textContent = otNotes.join(" ");
    $("htb-otnote").className = otNotes.length ? "htb-note warn" : "htb-note";
    $("htb-tbc").textContent = tbc.join(" ");
    $("htb-codenote").className = "htb-note";
    $("htb-chip").textContent =
      `DN${cfg.dn} × ${cfg.len} mm` +
      (cfg.ot.length
        ? ` · ${cfg.ot.length} off-take${cfg.ot.length > 1 ? "s" : ""}`
        : "");
    const bc = {};
    [d.fa, d.fb, ...d.ot.filter((o) => o.t === "F").map((o) => o.g.f)]
      .filter(Boolean)
      .forEach((f) => (bc[f.bolt] = (bc[f.bolt] || 0) + f.n));
    const ns = d.ot.filter((o) => o.t === "S").length,
      nf = d.ot.length - ns;
    const otSum =
      [
        ns ? `${ns} socket${ns > 1 ? "s" : ""}` : "",
        nf ? `${nf} branch${nf > 1 ? "es" : ""}` : "",
      ]
        .filter(Boolean)
        .join(", ") || "None";
    const bolts =
      Object.entries(bc)
        .map(([s, n]) => `${n} × ${s}`)
        .join(" + ") || "None";
    const facts = [
      ["Pipe", `Ø${d.od} × ${d.wt.toFixed(2)}, bore Ø${d.id.toFixed(1)}`],
      ["End A", d.fa ? d.fa.name : "Plain end"],
      ["End B", d.fb ? d.fb.name : "Plain end"],
      ["Off-takes", otSum],
      ["Bolts", bolts],
      ["Approx. mass", `${d.mass.toFixed(1)} kg`],
    ];
    $("htb-facts").innerHTML = facts
      .map(([k, v]) => `<div><dt>${k}</dt><dd>${esc(v)}</dd></div>`)
      .join("");
    fm.summary =
      `${d.base}: DN${cfg.dn} × ${cfg.len} mm F/F, ${d.fa ? d.fa.short : "plain"} / ${d.fb ? d.fb.short : "plain"}, 316 Sch10S` +
      (cfg.ot.length ? `, with ${otSum.toLowerCase()}.` : ".");
    // the summary starts with the base code; with off-takes the full design code is longer, so give it as well
    fm.design = `${d.ot.length ? `Design code ${d.code}. ` : ""}${fm.summary} Open this design: ${location.origin}${location.pathname}#${d.key}`;
    try {
      history.replaceState(null, "", "#" + d.key);
    } catch {}
    scene && scene.build(cfg);
    fmDesignChanged();
  }

  // ---- 3D scene
  let scene = null;
  (async () => {
    try {
      const base = "https://cdn.jsdelivr.net/npm/three@0.160.0";
      const [THREE, { OrbitControls }, { RoomEnvironment }] = await Promise.all(
        [
          import(base + "/+esm"),
          import(base + "/examples/jsm/controls/OrbitControls.js/+esm"),
          import(base + "/examples/jsm/environments/RoomEnvironment.js/+esm"),
        ],
      );
      scene = makeScene(THREE, OrbitControls, RoomEnvironment);
      $("htb-loading").remove();
      scene.build(cfg, true);
    } catch (err) {
      $("htb-loading").textContent =
        "The 3D view couldn’t load here. The drawing download and quote still work.";
    }
  })();

  function makeScene(THREE, OrbitControls, RoomEnvironment) {
    const canvas = $("htb-canvas"),
      view = $("htb-view");
    const renderer = new THREE.WebGLRenderer({
      canvas,
      antialias: true,
      alpha: true,
      preserveDrawingBuffer: true,
    });
    renderer.setPixelRatio(Math.min(2, window.devicePixelRatio || 1));
    renderer.toneMapping = THREE.ACESFilmicToneMapping;
    renderer.toneMappingExposure = 1.05;
    const sc = new THREE.Scene();
    const pm = new THREE.PMREMGenerator(renderer);
    sc.environment = pm.fromScene(new RoomEnvironment(), 0.04).texture;
    const key = new THREE.DirectionalLight(0xffffff, 1.2);
    key.position.set(1, 2, 1.5);
    sc.add(key);
    sc.add(new THREE.HemisphereLight(0xffffff, 0x8a949c, 0.9));
    const cam = new THREE.PerspectiveCamera(32, 1, 1, 50000);
    const ctl = new OrbitControls(cam, canvas);
    ctl.enableDamping = false;
    ctl.screenSpacePanning = true;
    ctl.zoomSpeed = 0.5;
    const steel = new THREE.MeshStandardMaterial({
      color: 0xdde2e6,
      metalness: 0.85,
      roughness: 0.36,
    });
    const brushed = new THREE.MeshStandardMaterial({
      color: 0xc6ccd1,
      metalness: 0.85,
      roughness: 0.42,
    });
    const weld = new THREE.MeshStandardMaterial({
      color: 0xa8a29a,
      metalness: 0.7,
      roughness: 0.55,
    });
    let group = null,
      radius = 500;
    const home = new THREE.Vector3(1, 0.62, 1.25).normalize();
    const render = () => renderer.render(sc, cam);
    ctl.addEventListener("change", render);

    const ring = (Ro, Ri, holes = []) => {
      const s = new THREE.Shape();
      s.absarc(0, 0, Ro, 0, Math.PI * 2, false);
      [[0, 0, Ri], ...holes].forEach(([x, y, r]) => {
        const h = new THREE.Path();
        h.absarc(x, y, r, 0, Math.PI * 2, true);
        s.holes.push(h);
      });
      return s;
    };
    const extrude = (shape, depth, x, mat) => {
      const g = new THREE.ExtrudeGeometry(shape, {
        depth,
        bevelEnabled: false,
        curveSegments: 96,
      });
      g.rotateY(Math.PI / 2);
      const m = new THREE.Mesh(g, mat);
      m.position.x = x;
      return m;
    };
    function fit(reset) {
      const w = view.clientWidth,
        h = view.clientHeight;
      renderer.setSize(w, h, false);
      cam.aspect = w / h;
      cam.updateProjectionMatrix();
      const vf = THREE.MathUtils.degToRad(cam.fov),
        hf = 2 * Math.atan(Math.tan(vf / 2) * cam.aspect);
      const dist = (radius / Math.sin(Math.min(vf, hf) / 2)) * 1.04;
      const dir = reset
        ? home.clone()
        : cam.position.clone().sub(ctl.target).normalize();
      if (reset) ctl.target.set(0, 0, 0);
      cam.position.copy(ctl.target).addScaledVector(dir, dist);
      cam.near = dist / 100;
      cam.far = dist * 10;
      cam.updateProjectionMatrix();
      // keep zoom within sensible limits: in to about a third of the fitted distance, out to 2.5 times
      ctl.minDistance = dist * 0.35;
      ctl.maxDistance = dist * 2.5;
      ctl.update();
      render();
    }
    function build(c, reset) {
      if (group) {
        group.traverse((o) => o.geometry && o.geometry.dispose());
        sc.remove(group);
      }
      group = new THREE.Group();
      const d = describe(c),
        R = d.od / 2,
        r = d.id / 2,
        L = c.len,
        set = 3;
      const holes = (f) =>
        Array.from({ length: f.n }, (_, i) => {
          const t = Math.PI / f.n + (2 * Math.PI * i) / f.n;
          return [
            (f.pcd / 2) * Math.cos(t),
            (f.pcd / 2) * Math.sin(t),
            f.hole / 2,
          ];
        });
      const x0 = d.fa ? set : 0,
        x1 = d.fb ? L - set : L;
      group.add(extrude(ring(R, r), x1 - x0, x0, brushed));
      const tw = Math.max(2.5, d.wt * 0.9);
      const addFlange = (f, x, weldX) => {
        group.add(extrude(ring(f.D / 2, R + 0.6, holes(f)), f.t, x, steel));
        const tor = new THREE.Mesh(
          new THREE.TorusGeometry(R + tw * 0.4, tw, 10, 96),
          weld,
        );
        tor.rotation.y = Math.PI / 2;
        tor.position.x = weldX;
        group.add(tor);
      };
      if (d.fa) addFlange(d.fa, 0, d.fa.t);
      if (d.fb) addFlange(d.fb, L - d.fb.t, L - d.fb.t);
      // off-takes: ring extruded along the branch axis u = (0, cos θ, sin θ)
      const along = (shape, a0, a1, o, mat) => {
        const gm = new THREE.ExtrudeGeometry(shape, {
          depth: a1 - a0,
          bevelEnabled: false,
          curveSegments: 64,
        });
        gm.translate(0, 0, a0);
        const m = new THREE.Mesh(gm, mat);
        m.rotation.x = clockAngle(o.k) - Math.PI / 2;
        m.position.x = o.p;
        group.add(m);
        return m;
      };
      let reachMax = 0;
      d.ot.forEach((o) => {
        const g = o.g;
        reachMax = Math.max(reachMax, g.top);
        if (o.t === "S")
          along(ring(g.sod / 2, g.bore / 2), g.r0 - 2, g.top, o, steel);
        else {
          along(
            ring(g.bod / 2, g.bid / 2),
            g.r0 - 2,
            g.top - g.f.t,
            o,
            brushed,
          );
          along(
            ring(g.f.D / 2, g.bod / 2 + 0.6, holes(g.f)),
            g.top - g.f.t,
            g.top,
            o,
            steel,
          );
          const bt = Math.max(2, g.bwt * 0.9),
            a = g.top - g.f.t,
            th0 = clockAngle(o.k);
          const tor = new THREE.Mesh(
            new THREE.TorusGeometry(g.bod / 2 + bt * 0.4, bt, 10, 72),
            weld,
          );
          tor.rotation.x = th0 - Math.PI / 2;
          tor.position.set(o.p, Math.cos(th0) * a, Math.sin(th0) * a);
          group.add(tor);
        }
      });
      group.position.x = -L / 2;
      sc.add(group);
      const Dm = Math.max(
        d.od,
        d.fa ? d.fa.D : 0,
        d.fb ? d.fb.D : 0,
        reachMax * 2,
      );
      radius = Math.hypot(L / 2, Dm / 2);
      fit(reset);
    }
    new ResizeObserver(() => fit(false)).observe(view);
    $("htb-reset").addEventListener("click", () => fit(true));
    return {
      build,
      snapshot: () => {
        render();
        return canvas.toDataURL("image/png");
      },
    };
  }

  // ---- files
  const status = (id, msg, warn) => {
    $(id).textContent = msg;
    $(id).className = warn ? "htb-note warn" : "htb-note";
  };
  async function saveFile(filename, data, mime) {
    const dl = await dlP;
    if (dl) {
      await dl.save({ filename, data });
      return;
    }
    const a = document.createElement("a");
    a.href = URL.createObjectURL(new Blob([data], { type: mime }));
    a.download = filename;
    document.body.append(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(a.href), 5000);
  }
  $("htb-dxf").addEventListener("click", async () => {
    try {
      await saveFile(
        `Hydromet ${codeOf(cfg)}.dxf`,
        buildDXF(cfg, today()),
        "application/dxf",
      );
      status(
        "htb-dlnote",
        "DXF drawing ready: front, end and isometric views, in mm.",
      );
    } catch {
      status("htb-dlnote", "The download was blocked or cancelled.", true);
    }
  });

  function specHTML() {
    const d = describe(cfg),
      img = scene ? scene.snapshot() : "",
      date = today();
    const rows = [
      ["Design code", d.code],
      ...(d.ot.length ? [["Base item code", d.base]] : []),
      ["Nominal size", `DN${cfg.dn}`],
      ["Length (face to face)", `${cfg.len} mm`],
      [
        "Pipe",
        `316 stainless Sch10S, Ø${d.od} OD × ${d.wt.toFixed(2)} wall, bore Ø${d.id.toFixed(1)}`,
      ],
      ["End A", endText(d.fa)],
      ["End B", endText(d.fb)],
      ...d.ot.map((o, i) => [`Off-take ${i + 1}`, otText(o)]),
      ["Approx. mass", `${d.mass.toFixed(1)} kg`],
      ["Date", date],
    ];
    return `<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Hydromet ${esc(d.code)}</title>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&display=swap" rel="stylesheet">
<style>@page{size:A4 landscape;margin:10mm}
*{box-sizing:border-box}body{font:13px/1.45 Inter,Arial,sans-serif;color:#14181c;margin:0;background:#e9edf0}
.sheet{width:277mm;height:190mm;margin:10mm auto;background:#fff;padding:7mm 8mm;display:flex;flex-direction:column;box-shadow:0 1px 4px rgba(0,0,0,.15)}
header{display:flex;justify-content:space-between;align-items:center;gap:8mm;background:#07407b;color:#fff;border-radius:3mm;padding:4mm 6mm;margin-bottom:4mm;-webkit-print-color-adjust:exact;print-color-adjust:exact}
header img{height:11mm;width:auto;display:block}.logo-alt{font:600 22px Inter,sans-serif}
.htitle{text-align:right}h1{font:600 21px/1.1 Inter,sans-serif;margin:0}.code{font-weight:600;font-size:13px;letter-spacing:.03em;color:#f7931e;margin-top:1mm;overflow-wrap:anywhere}
.hsub{font-size:11px;opacity:.85;margin-top:.5mm}.sub{color:#5b6670;font-size:12px}
.dwgwrap{flex:1;min-height:0;display:flex}.dwgwrap svg{width:100%;height:100%}
.two{flex:1;min-height:0;overflow:hidden;display:grid;grid-template-columns:1.15fr 1fr;gap:7mm}
.shot{border:1px solid #d9dfe4;border-radius:4px;background:#f3f6f8;display:flex;align-items:center;justify-content:center;overflow:hidden}
.shot img{max-width:100%;max-height:100%}
table{border-collapse:collapse;width:100%;font-size:11.5px;line-height:1.35}th,td{text-align:left;padding:1.4mm 2mm;border-bottom:1px solid #d9dfe4;vertical-align:top}
th{width:36%;color:#5b6670;font-weight:500}
.notes{margin-top:3mm;font-size:10.5px;color:#5b6670}.notes p{margin:0 0 1.5mm}
@media print{body{background:#fff}.sheet{margin:0;box-shadow:none;page-break-after:always;break-after:page}.sheet:last-child{page-break-after:auto;break-after:auto}}</style></head><body>
<section class="sheet">
<header><img src="${LOGO}" alt="Hydromet" onerror="this.outerHTML='&lt;span class=logo-alt&gt;Hydromet&lt;/span&gt;'"><div class="htitle"><h1>Flanged thimble · general arrangement</h1><div class="code">${esc(d.code)}</div><div class="hsub">All dimensions in mm · third angle projection · ${date}</div></div></header>
<div class="dwgwrap">${drawingSVG(cfg, date)}</div>
</section>
<section class="sheet">
<header><img src="${LOGO}" alt="Hydromet" onerror="this.outerHTML='&lt;span class=logo-alt&gt;Hydromet&lt;/span&gt;'"><div class="htitle"><h1>Flanged thimble · specification</h1><div class="code">${esc(d.code)}</div><div class="hsub">DN${cfg.dn} × ${cfg.len} mm face to face · ${date}</div></div></header>
<div class="two">
<div class="shot">${img ? `<img src="${img}" alt="3D view of ${esc(d.code)}">` : '<span class="sub">3D view not available</span>'}</div>
<div><table>${rows.map(([k, v]) => `<tr><th>${k}</th><td>${esc(v)}</td></tr>`).join("")}</table>
<div class="notes"><p>Flanges are slip-on, with bolt holes straddling the vertical and horizontal centrelines.</p>
<p>For quotation purposes only, not for construction. A final drawing is issued with the order acknowledgement.</p>
<p>Quote the design code above when you contact Hydromet.</p></div></div>
</div>
</section>
</body></html>`;
  }
  $("htb-spec").addEventListener("click", async () => {
    const html = specHTML(),
      name = `Hydromet ${codeOf(cfg)} spec.html`;
    if (!window.claude) {
      const w = window.open("", "_blank");
      if (w) {
        w.document.write(html);
        w.document.close();
        setTimeout(() => {
          try {
            w.focus();
            w.print();
          } catch {}
        }, 900);
        status(
          "htb-dlnote",
          "Spec sheet opened. Choose “Save as PDF” in the print window.",
        );
        return;
      }
    }
    try {
      await saveFile(name, html, "text/html");
      status(
        "htb-dlnote",
        "Spec sheet saved. Open it and print to PDF if you need one.",
      );
    } catch {
      status("htb-dlnote", "The download was blocked or cancelled.", true);
    }
  });

  // ---- spec sheet as a real PDF file (same two pages as specHTML), built in the browser
  // svg2pdf imports jspdf@2.5.1 from jsDelivr, so load that exact URL and both share one jsPDF.
  let pdfLibs = null;
  const loadPdfLibs = () =>
    (pdfLibs ||= Promise.all([
      import("https://cdn.jsdelivr.net/npm/jspdf@2.5.1/+esm"),
      import("https://cdn.jsdelivr.net/npm/svg2pdf.js@2.2.4/+esm"),
    ])
      .then(([a, b]) => ({ jsPDF: a.jsPDF, svg2pdf: b.svg2pdf }))
      .catch((err) => {
        pdfLibs = null;
        throw err;
      }));
  // The built-in PDF fonts only cover Latin-1 (Ø, ×, · are fine); swap the few other characters we use.
  const pdfText = (s) =>
    String(s)
      .replace(/[‘’]/g, "'")
      .replace(/[“”]/g, '"')
      .replace(/[–—]/g, "-")
      .replace(/…/g, "...")
      .replace(/[^\x00-\xFF]/g, "?");
  const svgEl = (src) =>
    new DOMParser().parseFromString(src, "image/svg+xml").documentElement;
  // The 3D snapshot has a transparent background: flatten it onto the panel colour as a JPEG to keep the PDF small.
  const toJpeg = (src) =>
    new Promise((res) => {
      const im = new Image();
      im.onload = () => {
        const c = document.createElement("canvas");
        c.width = im.naturalWidth;
        c.height = im.naturalHeight;
        const x = c.getContext("2d");
        x.fillStyle = "#f3f6f8";
        x.fillRect(0, 0, c.width, c.height);
        x.drawImage(im, 0, 0);
        res({ url: c.toDataURL("image/jpeg", 0.88), w: c.width, h: c.height });
      };
      im.onerror = () => res(null);
      im.src = src;
    });
  let logoP = null;
  const loadLogo = () =>
    (logoP ||= fetch(LOGO)
      .then((r) => (r.ok ? r.text() : null))
      .catch(() => null));

  async function specPDF() {
    const { jsPDF, svg2pdf } = await loadPdfLibs();
    const d = describe(cfg),
      date = today(),
      snap = scene ? await toJpeg(scene.snapshot()) : null,
      logoSrc = await loadLogo();
    const doc = new jsPDF({
      orientation: "landscape",
      unit: "mm",
      format: "a4",
      compress: true,
    });
    doc.setProperties({
      title: pdfText(`Hydromet ${d.code}`),
      subject: "Flanged thimble specification",
      creator: "Hydromet thimble builder",
    });
    const M = 10,
      PW = 297 - 2 * M,
      TOP = M + 23,
      BOT = 210 - M;
    // svg2pdf needs the SVG in the document to resolve styles; keep it off screen while it draws
    const draw = async (src, x, y, width, height) => {
      const host = document.createElement("div");
      host.style.cssText =
        "position:fixed;left:-10000px;top:0;width:1000px;height:1000px;overflow:hidden";
      const el = svgEl(src);
      host.append(el);
      document.body.append(host);
      try {
        await svg2pdf(el, doc, { x, y, width, height });
      } finally {
        host.remove();
      }
    };
    const header = async (title, sub) => {
      doc.setFillColor("#07407b");
      doc.roundedRect(M, M, PW, 19, 3, 3, "F");
      let logoOk = false;
      if (logoSrc) {
        try {
          const vb = (svgEl(logoSrc).getAttribute("viewBox") || "")
            .split(/[\s,]+/)
            .map(Number);
          const h = 10,
            w = vb.length === 4 && vb[3] ? (h * vb[2]) / vb[3] : 40;
          await draw(logoSrc, M + 6, M + 4.5, Math.min(w, 90), h);
          logoOk = true;
        } catch {}
      }
      if (!logoOk) {
        doc.setFont("helvetica", "bold");
        doc.setFontSize(18);
        doc.setTextColor("#ffffff");
        doc.text("Hydromet", M + 6, M + 12);
      }
      const R = M + PW - 6;
      doc.setFont("helvetica", "bold");
      doc.setFontSize(15);
      doc.setTextColor("#ffffff");
      doc.text(pdfText(title), R, M + 7.2, { align: "right" });
      doc.setFontSize(10);
      doc.setTextColor("#f7931e");
      doc.text(pdfText(d.code), R, M + 12.2, { align: "right" });
      doc.setFont("helvetica", "normal");
      doc.setFontSize(8);
      doc.setTextColor("#dbe6f1");
      doc.text(pdfText(sub), R, M + 16.2, { align: "right" });
    };

    // page 1: general arrangement drawing
    await header(
      "Flanged thimble · general arrangement",
      `All dimensions in mm · third angle projection · ${date}`,
    );
    let svg = pdfText(drawingSVG(cfg, date));
    const [, , vw, vh] = svg
      .match(/viewBox="([^"]+)"/)[1]
      .split(" ")
      .map(Number);
    const boxW = PW,
      boxH = BOT - TOP - 2,
      scale = Math.min(boxW / vw, boxH / vh);
    // the web drawing uses screen-pixel line widths (non-scaling-stroke); turn those into drawing units for paper
    const k = 0.2646 / scale; // 1 CSS px = 0.2646 mm
    svg = svg
      .replace(/vector-effect:non-scaling-stroke;/g, "")
      .replace(
        /stroke-width:([\d.]+)/g,
        (m, w) => `stroke-width:${(+w * k).toFixed(3)}`,
      );
    await draw(
      svg,
      M + (boxW - vw * scale) / 2,
      TOP + 2 + (boxH - vh * scale) / 2,
      vw * scale,
      vh * scale,
    );

    // page 2: picture and specification table
    doc.addPage("a4", "landscape");
    await header(
      "Flanged thimble · specification",
      `DN${cfg.dn} × ${cfg.len} mm face to face · ${date}`,
    );
    const leftW = 145,
      gap = 7,
      rightX = M + leftW + gap,
      rightW = PW - leftW - gap,
      H = BOT - TOP;
    doc.setFillColor("#f3f6f8");
    doc.setDrawColor("#d9dfe4");
    doc.setLineWidth(0.3);
    doc.roundedRect(M, TOP, leftW, H, 1.5, 1.5, "FD");
    if (snap) {
      const s = Math.min((leftW - 4) / snap.w, (H - 4) / snap.h),
        iw = snap.w * s,
        ih = snap.h * s;
      doc.addImage(
        snap.url,
        "JPEG",
        M + (leftW - iw) / 2,
        TOP + (H - ih) / 2,
        iw,
        ih,
      );
    } else {
      doc.setFontSize(10);
      doc.setTextColor("#5b6670");
      doc.text("3D view not available", M + leftW / 2, TOP + H / 2, {
        align: "center",
      });
    }
    const rows = [
      ["Design code", d.code],
      ...(d.ot.length ? [["Base item code", d.base]] : []),
      ["Nominal size", `DN${cfg.dn}`],
      ["Length (face to face)", `${cfg.len} mm`],
      [
        "Pipe",
        `316 stainless Sch10S, Ø${d.od} OD × ${d.wt.toFixed(2)} wall, bore Ø${d.id.toFixed(1)}`,
      ],
      ["End A", endText(d.fa)],
      ["End B", endText(d.fb)],
      ...d.ot.map((o, i) => [`Off-take ${i + 1}`, otText(o)]),
      ["Approx. mass", `${d.mass.toFixed(1)} kg`],
      ["Date", date],
    ];
    const thW = rightW * 0.36,
      lh = 4.1,
      pad = 1.4;
    let y = TOP;
    doc.setFontSize(9);
    doc.setLineWidth(0.2);
    for (const [kTxt, v] of rows) {
      const kl = doc.splitTextToSize(pdfText(kTxt), thW - 2 * pad),
        vl = doc.splitTextToSize(pdfText(v), rightW - thW - 2 * pad);
      const rh = Math.max(kl.length, vl.length) * lh + 2 * pad;
      doc.setFont("helvetica", "normal");
      doc.setTextColor("#5b6670");
      doc.text(kl, rightX + pad, y + pad + 3);
      doc.setTextColor("#14181c");
      doc.text(vl, rightX + thW + pad, y + pad + 3);
      y += rh;
      doc.line(rightX, y, rightX + rightW, y);
    }
    y += 5;
    doc.setFontSize(8.5);
    doc.setTextColor("#5b6670");
    for (const n of [
      "Flanges are slip-on, with bolt holes straddling the vertical and horizontal centrelines.",
      "For quotation purposes only, not for construction. A final drawing is issued with the order acknowledgement.",
      "Quote the design code above when you contact Hydromet.",
    ]) {
      const l = doc.splitTextToSize(n, rightW);
      doc.text(l, rightX, y);
      y += l.length * 3.8 + 1.5;
    }
    return doc.output("blob");
  }

  // ---- Forminator quote form (the page's quote form; the builder no longer has its own)
  // 1. Any element with class "htb-sum" (e.g. <p class="htb-sum"></p> in a Forminator HTML field) shows the design summary.
  // 2. A Forminator Hidden field set to Default value "Custom value" = "thimble-design" is filled with the design code,
  //    summary and a link back to the design. htb_forminator_design_value() in the plugin lets that value through on submit.
  // 3. File fields get an "Attach thimble spec sheet" button: fields given the CSS class "htb-spec-upload",
  //    otherwise the first file field in the first Forminator form on the page.
  // Forms loaded later (Forminator's AJAX load option) are picked up too.
  const FM_MARKER = "thimble-design";
  const fm = {
    inputs: new Set(),
    hidden: new Set(),
    timer: 0,
    summary: "",
    design: "",
  };
  const fmFileName = () => `Hydromet ${codeOf(cfg)} spec.pdf`;
  function fmFindInputs() {
    const tagged = [
      ...document.querySelectorAll(
        '.forminator-custom-form .htb-spec-upload input[type="file"]',
      ),
    ];
    const list = tagged.length
      ? tagged
      : [
          ...document.querySelectorAll(
            '.forminator-custom-form input[type="file"]',
          ),
        ].slice(0, 1);
    list.filter((i) => !fm.inputs.has(i)).forEach(fmSetup);
    document
      .querySelectorAll(
        `.forminator-custom-form input[type="hidden"][value="${FM_MARKER}"]`,
      )
      .forEach((i) => fm.hidden.add(i));
    fmSync();
  }
  function fmSync() {
    document.querySelectorAll(".htb-sum").forEach((el) => {
      el.textContent = fm.summary;
    });
    // set the attribute too, so Forminator's form reset after a submission keeps the design rather than the marker
    fm.hidden.forEach((i) => {
      i.value = fm.design;
      i.setAttribute("value", fm.design);
    });
  }
  function fmSetup(input) {
    fm.inputs.add(input);
    const multi = input.multiple || !!input.closest(".forminator-multi-upload");
    const box = document.createElement("div");
    box.className = "htb-fm";
    box.innerHTML =
      '<button type="button" class="htb-fm-btn thimble-btn">Attach thimble spec sheet</button><p class="htb-fm-note" role="status"></p>';
    const btn = box.querySelector("button"),
      note = box.querySelector("p");
    const field = input.closest(".forminator-field") || input.parentElement;
    field.prepend(box); // first in the row, before the "Upload file" label
    const st = { input, multi, btn, note, ours: null, seq: 0 };
    input._htb = st;
    btn.addEventListener("click", () => fmAttach(st));
    // if the visitor swaps in their own file, stop replacing it when the design changes
    input.addEventListener("change", () => {
      const f = input.files && input.files[0];
      if (
        st.ours &&
        !(f && f.name === st.ours.name && f.size === st.ours.size)
      ) {
        st.ours = null;
        note.textContent = "";
        btn.textContent = "Attach thimble spec sheet";
      }
    });
  }
  async function fmAttach(st, auto) {
    const seq = ++st.seq;
    st.btn.disabled = true;
    if (!auto) st.note.textContent = "Making your spec sheet…";
    st.note.classList.remove("warn");
    try {
      const blob = await specPDF();
      if (seq !== st.seq) return; // the design changed again while this one was being made
      const file = new File([blob], fmFileName(), {
        type: "application/pdf",
        lastModified: Date.now(),
      });
      const dt = new DataTransfer();
      dt.items.add(file);
      st.ours = file;
      st.input.files = dt.files;
      st.input.dispatchEvent(new Event("change", { bubbles: true })); // Forminator updates its label / uploads from this
      const kb = Math.max(1, Math.round(file.size / 1024));
      st.note.textContent = st.multi
        ? `Attached ${file.name} (${kb} KB). If you change the design, attach it again and remove the old one.`
        : `Attached ${file.name} (${kb} KB). It updates automatically if you change the design.`;
      st.btn.textContent = "Attach again";
    } catch (err) {
      if (seq !== st.seq) return;
      st.note.textContent =
        "Sorry, the PDF couldn’t be made here. Use “Save spec sheet” above, save it as a PDF, then choose it with the file button.";
      st.note.classList.add("warn");
    } finally {
      if (seq === st.seq) st.btn.disabled = false;
    }
  }
  // called by update(): keep an attached spec sheet in step with the design (single-file fields only;
  // a multi-file field uploads on every change, so there the visitor re-attaches by hand)
  function fmDesignChanged() {
    fmSync();
    clearTimeout(fm.timer);
    fm.timer = setTimeout(
      () =>
        fm.inputs.forEach((i) => {
          const st = i._htb,
            f = i.files && i.files[0];
          if (
            st &&
            st.ours &&
            !st.multi &&
            f &&
            f.name === st.ours.name &&
            f.size === st.ours.size
          )
            fmAttach(st, true);
        }),
      900,
    );
  }
  fmFindInputs();
  if (!fm.inputs.size && !fm.hidden.size) {
    const mo = new MutationObserver(() => {
      fmFindInputs();
      if (fm.inputs.size || fm.hidden.size) mo.disconnect();
    });
    mo.observe(document.body, { childList: true, subtree: true });
  }

  update();
}
