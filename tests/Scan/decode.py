#!/usr/bin/env python3
"""Rasterise every page of every PDF in <dir> (manifest.json from generate.php) at 300 and 150 dpi, plus a degraded
variant (blur, contrast loss, noise, slight rotation, JPEG - a photocopy/phone-camera approximation), and decode the QR with
four decoders: ZBar (pyzbar), ZXing-C++ (zxing-cpp), OpenCV QRCodeDetectorAruco (full page + framed crop) and OpenCV's classic QRCodeDetector. The classic OpenCV detector is
known to be weak on full pages (it also rejects valid codes from other generators), so OpenCV results are informational; ZBar and ZXing-C++ gate. Exit code 1 if the thresholds are not met.
pip install opencv-python-headless pyzbar zxing-cpp numpy pillow ; apt install libzbar0 poppler-utils
"""
import glob, json, os, subprocess, sys, tempfile
import cv2, numpy as np
from pyzbar import pyzbar
import zxingcpp

d = sys.argv[1]
manifest = json.load(open(os.path.join(d, 'manifest.json')))
cvdet = cv2.QRCodeDetector()
aruco = cv2.QRCodeDetectorAruco()
rng = np.random.default_rng(7)


def dec_cv(img):
    try:
        v, _, _ = cvdet.detectAndDecode(img)
        return [v] if v else []
    except Exception:
        return []


def dec_aruco(img):
    try:
        v, _, _ = aruco.detectAndDecode(img)
        return [v] if v else []
    except Exception:
        return []


def framed(img):
    # what a scanner app sees once the user points at the code: the header corner (top-right, every page) with a little white around it
    h, w = img.shape
    crop = img[: int(h * 0.28), int(w * 0.5):]
    return cv2.copyMakeBorder(crop, 40, 40, 40, 40, cv2.BORDER_CONSTANT, value=255)


def dec_zxing(img):
    return [r.text for r in zxingcpp.read_barcodes(img, formats=zxingcpp.BarcodeFormat.QRCode)]


def dec_zbar(img):
    return [r.data.decode('utf-8', 'replace') for r in pyzbar.decode(img, symbols=[pyzbar.ZBarSymbol.QRCODE])]


def degrade(g, dpi):
    """Photocopy / phone-photo approximation: 0.10 mm blur (sigma), contrast squeezed to ~65 %, sensor noise, 1 deg skew, JPEG q55."""
    g = cv2.GaussianBlur(g, (0, 0), 0.10 * dpi / 25.4)
    g = (g.astype(np.float32) * 0.65 + 60).clip(0, 255)
    g = g + rng.normal(0, 6, g.shape)
    h, w = g.shape
    m = cv2.getRotationMatrix2D((w / 2, h / 2), 1.0, 1.0)
    g = cv2.warpAffine(g.astype(np.float32), m, (w, h), borderValue=235)
    ok, buf = cv2.imencode('.jpg', g.clip(0, 255).astype(np.uint8), [cv2.IMWRITE_JPEG_QUALITY, 55])
    return cv2.imdecode(buf, cv2.IMREAD_GRAYSCALE)


def work(item):
    name, info = item
    out = []
    with tempfile.TemporaryDirectory() as tmp:
        pdf = os.path.join(d, name)
        for dpi in (300, 150):
            prefix = os.path.join(tmp, str(dpi))
            subprocess.run(['pdftoppm', '-r', str(dpi), '-gray', '-png', pdf, prefix], check=True)
            pages = sorted(glob.glob(prefix + '*.png'))
            if len(pages) != info['pages']:
                out.append(((dpi, 'pages', 'count'), False, name))
            for p in pages:
                g = cv2.imread(p, cv2.IMREAD_GRAYSCALE)
                variants = [('clean', g)] + ([('degraded', degrade(g, dpi))] if dpi == 300 else [])
                for vname, img in variants:
                    for dname, fn in (('opencv-classic', dec_cv), ('opencv-aruco', dec_aruco), ('opencv-aruco-framed', lambda i: dec_aruco(framed(i))), ('zbar', dec_zbar), ('zxing-cpp', dec_zxing)):
                        out.append(((dpi, vname, dname), info['url'] in fn(img), f'{name}:{os.path.basename(p)}'))
    return out


if __name__ == '__main__':
    from multiprocessing import Pool
    stats, fails = {}, []
    with Pool(max(1, (os.cpu_count() or 2))) as pool:
        for res in pool.imap_unordered(work, manifest.items()):
            for key, ok, label in res:
                t = stats.setdefault(key, [0, 0])
                t[0] += 1 if ok else 0
                t[1] += 1
                if not ok:
                    fails.append((label,) + key)
    print('QR decode results (pages decoded / pages):')
    bad = False
    for (dpi, vname, dname), (ok, n) in sorted(stats.items()):
        pct = 100.0 * ok / n
        need = 0 if dname.startswith('opencv') else (100.0 if (vname in ('clean', 'pages') and dpi == 300) else (98.0 if vname == 'degraded' else 0))
        flag = '' if pct >= need else '  <-- BELOW THRESHOLD'
        bad |= pct < need
        print(f'  {dpi} dpi {vname:8s} {dname:19s} {ok}/{n} = {pct:.2f}%{flag}')
    shown = {}
    for f in sorted(fails):
        shown[f[1:]] = shown.get(f[1:], 0) + 1
        if shown[f[1:]] <= 8:
            print('  fail:', f)
    sys.exit(1 if bad else 0)
