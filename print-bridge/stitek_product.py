#!/usr/bin/env python3
"""Cenový štítek PRODUKTU pro Brother QL-8xx — 1:1 port renderu z naskladňovací
Mac appky (macapp/app.py: render_label / render_label_big / _label_logo).
Server je Linux → místo Arial se používá DejaVu Sans (rozměry zachované).
Vstup: dict(nazev, barva, stav, uloziste, baterie, ram, procesor, cpu, gpu, sn, cena, mac).
Výstup: PIL Image připravený k tisku (velký MacBook štítek už OTOČENÝ na 696 šířky).
"""
import os

from PIL import Image, ImageDraw, ImageFont

_DIR = os.path.dirname(os.path.abspath(__file__))


def _lblfont(sz, bold=False):
    cands = ([
        "/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf",
        "/System/Library/Fonts/Supplemental/Arial Bold.ttf",
    ] if bold else [
        "/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf",
        "/System/Library/Fonts/Supplemental/Arial.ttf",
    ])
    for p in cands:
        try:
            return ImageFont.truetype(p, sz)
        except Exception:
            pass
    return ImageFont.load_default()


def _stav_label(v):
    """A/B/C se na štítku píší i slovem (přání majitele): A=Zánovní, B=Použitý,
    C=Opotřebený. Ostatní stavy (Nový, Zánovní, D…) zůstávají beze změny."""
    t = (v or "").strip()
    if not t:
        return t
    first = t.replace("—", " ").replace("–", " ").split()[0].lower()
    return {"a": "A — Zánovní", "b": "B — Použitý", "c": "C — Opotřebený"}.get(first, t)


def _label_logo():
    lg = Image.open(os.path.join(_DIR, "label_logo.png")).convert("RGBA")
    flat = Image.alpha_composite(Image.new("RGBA", lg.size, (255, 255, 255, 255)), lg).convert("L")
    z = Image.new("L", flat.size, 0)
    logo = Image.merge("RGBA", (z, z, z, flat.point(lambda p: 255 - p)))
    bb = logo.getbbox()
    return logo.crop(bb) if bb else logo


def render_label_big(data):
    """Velký MacBook štítek na šířku (1031×696), do tiskárny se otáčí o 90°."""
    # akce=True → cenový pás ČISTĚ červený (červená vrstva pásky DK-22251)
    W, H, BAR = 1031, 696, ((255, 0, 0) if data.get("akce") else (0, 0, 0))
    logo = _label_logo()
    img = Image.new("RGB", (W, H), "white")
    d = ImageDraw.Draw(img)
    PAD = 44

    def fit(t, mw, st):
        s = st
        while s > 30:
            f = _lblfont(s, True)
            if d.textlength(t, font=f) <= mw:
                return f
            s -= 2
        return _lblfont(30, True)

    nazev = data["nazev"] or "—"
    d.text((PAD, 26), nazev, font=fit(nazev, W - 2 * PAD, 88), fill="black")
    DIV1 = 150
    d.line([PAD, DIV1, W - PAD, DIV1], fill="black", width=4)
    rows = [("Barva:", data.get("barva", "")), ("Stav:", _stav_label(data.get("stav", ""))), ("Úložiště:", data.get("uloziste", ""))]
    if data.get("ram"): rows.append(("RAM:", data["ram"]))
    if data.get("procesor"): rows.append(("Procesor:", data["procesor"]))
    if data.get("cpu") and data.get("gpu"):
        rows.append(("CoreCPU/GPU:", str(data["cpu"]) + "/" + str(data["gpu"])))
    elif data.get("cpu"):
        rows.append(("Jader CPU:", data["cpu"]))
    elif data.get("gpu"):
        rows.append(("Jader GPU:", data["gpu"]))
    if data.get("baterie"): rows.append(("Baterie:", data["baterie"]))
    if data.get("sn"): rows.append(("SN/IMEI:", data["sn"]))
    rows = [(l, x) for l, x in rows if x]
    n = len(rows)
    if n <= 5:
        y, step, fs_l, fs_v = 176, 62, 42, 50
    elif n == 6:
        y, step, fs_l, fs_v = 172, 56, 40, 47
    elif n == 7:
        y, step, fs_l, fs_v = 168, 50, 36, 43
    else:
        y, step, fs_l, fs_v = 164, 45, 32, 39
    fl, fv = _lblfont(fs_l, False), _lblfont(fs_v, True)
    fv_sn = _lblfont(min(fs_v, 40), True)
    max_vw = W - (PAD + 300) - PAD
    def value_font(v, base, minimum):
        s = base
        while s > minimum:
            f = _lblfont(s, True)
            if d.textlength(v, font=f) <= max_vw:
                return f
            s -= 1
        return _lblfont(minimum, True)
    def fit_lbl(lb, col):
        sz = fs_l
        while sz > 20 and d.textlength(lb, font=_lblfont(sz, False)) > col - 16:
            sz -= 1
        return _lblfont(sz, False)
    for lb, v in rows:
        vf = fv_sn if lb == "SN/IMEI:" else value_font(v, fs_v, 26)
        d.text((PAD, y + 5), lb, font=fit_lbl(lb, 300), fill="black")
        d.text((PAD + 300, y), v, font=vf, fill="black")
        y += step
    ph = 118
    py1 = H - 24
    py0 = py1 - ph
    lh = 212   # logo o ~15 % menší (dřív 250) — přání majitele 28. 11. 2026
    lr = logo.resize((max(1, int(logo.width * lh / logo.height)), lh))
    cy = (DIV1 + py0) // 2
    img.paste(lr, (W - PAD - lr.width, cy - lr.height // 2), lr)
    cena = data.get("cena") or "—"
    fp = _lblfont(78, True)
    cw = d.textlength(cena, font=fp)
    px1 = W - 12
    px0 = px1 - (cw + 106)
    d.rounded_rectangle([px0, py0, px1, py1], radius=50, fill=BAR, corners=(True, False, False, True))
    asc, desc = fp.getmetrics()
    tx = px0 + ((px1 - px0) - cw) / 2
    ty = py0 + (ph - (asc + desc)) // 2
    d.text((tx, ty), cena, font=fp, fill="white")
    return img


# ── čárový kód pod cenou (v4.9.9) ────────────────────────────────────────────
# Nízký Code128 (5 mm) přes celou šířku štítku: pokladna kus načte čtečkou podle
# kódu produktu (SN / IMEI / AFX-…). Moduly se kreslí přesně po celých bodech
# tiskárny (300 dpi, bez převzorkování), čáry běží po směru posuvu pásky.
BARCODE_H = 59          # 5 mm při 300 dpi (11,8 bodu na mm)
BARCODE_GAP = 6         # mezera mezi cenou a kódem
BARCODE_BOTTOM = 12     # spodní okraj (rezerva pro střih)


def _code128_modules(code):
    """'1101…' moduly Code128 (python-barcode volí sadu B/C sám), nebo '' když nejde."""
    code = "".join(ch for ch in (code or "").strip() if 32 <= ord(ch) < 127)
    if len(code) < 2:
        return ""
    try:
        import barcode
        return barcode.get("code128", code).build()[0]
    except Exception:
        return ""


def _with_barcode(img, code):
    """Štítek + pruh s čárovým kódem dole. Bez kódu / bez knihovny vrátí štítek beze změny."""
    mods = _code128_modules(code)
    if not mods:
        return img
    W = img.width
    quiet = 24                                   # klidová zóna u okrajů (≥ 10 modulů)
    room = W - 2 * quiet
    mw = 3 if len(mods) * 3 <= room else (2 if len(mods) * 2 <= room else 0)
    if not mw:
        return img                               # extrémně dlouhý kód se nevejde čitelně
    H2 = img.height + BARCODE_GAP + BARCODE_H + BARCODE_BOTTOM
    out = Image.new("RGB", (W, H2), "white")
    out.paste(img, (0, 0))
    d = ImageDraw.Draw(out)
    x = (W - len(mods) * mw) // 2
    y0 = img.height + BARCODE_GAP
    y1 = y0 + BARCODE_H - 1
    i = 0
    while i < len(mods):                         # souvislé tmavé moduly = jedna čára
        if mods[i] == "1":
            j = i
            while j < len(mods) and mods[j] == "1":
                j += 1
            d.rectangle([x + i * mw, y0, x + j * mw - 1, y1], fill=(0, 0, 0))
            i = j
        else:
            i += 1
    return out


def render_product_label(data):
    """Malý štítek 696×470 (+ pruh s čárovým kódem kusu, v4.9.9); MacBook = velký
    na šířku, vrací se UŽ otočený (696×1031)."""
    if data.get("mac"):
        big = render_label_big(data)
        return big.transpose(Image.Transpose.ROTATE_90)
    return _with_barcode(_render_small(data), data.get("kod") or data.get("sn") or "")


def _render_small(data):
    W, H, BAR = 696, 470, ((255, 0, 0) if data.get("akce") else (0, 0, 0))
    logo = _label_logo()
    img = Image.new("RGB", (W, H), "white")
    d = ImageDraw.Draw(img)
    PAD = 30

    def fit(t, mw, st):
        s = st
        while s > 22:
            f = _lblfont(s, True)
            if d.textlength(t, font=f) <= mw:
                return f
            s -= 2
        return _lblfont(22, True)

    nazev = data["nazev"] or "—"
    d.text((PAD, 20), nazev, font=fit(nazev, W - 2 * PAD, 64), fill="black")
    DIV1 = 106
    d.line([PAD, DIV1, W - PAD, DIV1], fill="black", width=3)
    rows = [("Barva:", data.get("barva", "")), ("Stav:", _stav_label(data.get("stav", ""))), ("Úložiště:", data.get("uloziste", ""))]
    if data.get("ram"): rows.append(("RAM:", data["ram"]))
    if data.get("procesor"): rows.append(("Procesor:", data["procesor"]))
    if data.get("cpu") and data.get("gpu"):
        rows.append(("CoreCPU/GPU:", str(data["cpu"]) + "/" + str(data["gpu"])))
    elif data.get("cpu"):
        rows.append(("Jader CPU:", data["cpu"]))
    elif data.get("gpu"):
        rows.append(("Jader GPU:", data["gpu"]))
    if data.get("baterie"): rows.append(("Baterie:", data["baterie"]))
    if data.get("sn"): rows.append(("SN/IMEI:", data["sn"]))
    rows = [(l, x) for l, x in rows if x]
    n = len(rows)
    if n <= 4:
        y, step, fs_l, fs_v = 124, 48, 31, 38
    elif n == 5:
        y, step, fs_l, fs_v = 118, 44, 31, 38
    elif n == 6:
        y, step, fs_l, fs_v = 112, 38, 27, 33
    elif n == 7:
        y, step, fs_l, fs_v = 110, 33, 24, 29
    else:
        y, step, fs_l, fs_v = 106, 29, 21, 26
    fl, fv = _lblfont(fs_l, False), _lblfont(fs_v, True)
    fv_sn = _lblfont(min(fs_v, 27), True)
    # logo se počítá dřív než řádky — hodnoty, které mu leží v cestě, se musí
    # vejít PŘED něj (dlouhé Intely jinak končily nečitelně pod jablkem)
    lh = 128   # logo o ~15 % menší (dřív 150) — přání majitele 28. 11. 2026
    lr = logo.resize((max(1, int(logo.width * lh / logo.height)), lh))
    logo_cy = (DIV1 + 344) // 2
    logo_x = W - PAD - lr.width
    logo_y0, logo_y1 = logo_cy - lh // 2, logo_cy + lh // 2
    max_vw = W - (PAD + 200) - PAD
    max_vw_logo = logo_x - 14 - (PAD + 200)
    def value_font(v, base, minimum, mw):
        s = base
        while s > minimum:
            f = _lblfont(s, True)
            if d.textlength(v, font=f) <= mw:
                return f
            s -= 1
        return _lblfont(minimum, True)
    def clip(v, f, mw):
        if d.textlength(v, font=f) <= mw:
            return v
        while v and d.textlength(v + '…', font=f) > mw:
            v = v[:-1]
        return (v.rstrip(' ,/(') + '…') if v else ''
    def fit_lbl(lb, col):
        sz = fs_l
        while sz > 16 and d.textlength(lb, font=_lblfont(sz, False)) > col - 12:
            sz -= 1
        return _lblfont(sz, False)
    for lb, v in rows:
        mw = max_vw_logo if (y + fs_v > logo_y0 and y < logo_y1) else max_vw
        vf = fv_sn if lb == "SN/IMEI:" else value_font(v, fs_v, 18, mw)
        d.text((PAD, y + 5), lb, font=fit_lbl(lb, 200), fill="black")
        d.text((PAD + 200, y), clip(v, vf, mw), font=vf, fill="black")
        y += step
    img.paste(lr, (logo_x, logo_cy - lr.height // 2), lr)
    cena = data.get("cena") or "—"
    fp = _lblfont(52, True)
    cw = d.textlength(cena, font=fp)
    ph = 88
    py1 = H - 14
    py0 = py1 - ph
    px1 = W - 8
    px0 = px1 - (cw + 78)
    d.rounded_rectangle([px0, py0, px1, py1], radius=38, fill=BAR, corners=(True, False, False, True))
    asc, desc = fp.getmetrics()
    tx = px0 + ((px1 - px0) - cw) / 2
    ty = py0 + (ph - (asc + desc)) // 2
    d.text((tx, ty), cena, font=fp, fill="white")
    return img
