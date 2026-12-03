"""Build Muster avatar portraits from character-sheet PNGs (adapted from Face to Face Bible tools).

1. Finds the front-facing headshot (top-left tile of the sheet's face grid) with the face mesh.
2. Crops a 640x800 portrait on white, sharpened (avatar/portraits/<key>.jpg).
3. Cuts the person out: rembg (isnet-general-use) -> matte firmed against the white backdrop
   -> white fringe removed -> shoulders faded at the sides  (avatar/portraits/<key>.webp).
4. Stores the 468-point face mesh the mouth/eye animation needs (avatar/portraits/<key>.json).

Usage:  pip install rembg[cpu] opencv-python-headless scipy pillow   (and: npm i playwright)
        python3 tools/avatars/build_portraits.py path/to/AvatarImages jill katie kevin mike
For big hair or veils that the AI matte misses, add --colorkey <key> to rebuild that cut-out from the
pure-white background instead (same approach as make_cutout_colorkey.py).
"""
import sys, os, json, subprocess, tempfile, numpy as np, cv2
from PIL import Image
from scipy import ndimage as nd

HERE = os.path.dirname(os.path.abspath(__file__)); ROOT = os.path.abspath(os.path.join(HERE, '..', '..'))
OUT = os.path.join(ROOT, 'avatar', 'portraits'); os.makedirs(OUT, exist_ok=True)
args = sys.argv[1:]; colorkey = set()
while '--colorkey' in args: i = args.index('--colorkey'); colorkey.add(args[i + 1]); del args[i:i + 2]   # repeatable
SRC, keys = args[0], [k.lower() for k in args[1:]]

def facemesh(paths):
    tmp = tempfile.mktemp(suffix='.json')
    subprocess.run(['node', os.path.join(HERE, 'facemesh.js'), tmp] + paths, check=True, cwd=ROOT)
    return json.load(open(tmp))

def find_sheet(k):
    for f in os.listdir(SRC):
        if os.path.splitext(f)[0].lower() == k: return os.path.join(SRC, f)
    raise SystemExit(f'No image for {k} in {SRC}')

# ---- 1-2: locate the front headshot and crop a 640x800 portrait
regions = {}
for k in keys:
    im = cv2.imread(find_sheet(k)); H, W = im.shape[:2]
    rx0, rx1, ry0, ry1 = int(.53 * W), int(.80 * W), 0, int(.36 * H)
    big = cv2.resize(im[ry0:ry1, rx0:rx1], None, fx=2, fy=2, interpolation=cv2.INTER_CUBIC)
    p = os.path.join(tempfile.gettempdir(), f'region_{k}.png'); cv2.imwrite(p, big); regions[k] = (p, im, rx0, ry0, big.shape)
fm = facemesh([regions[k][0] for k in keys])
crops = {}
for k in keys:
    p, im, rx0, ry0, (bh, bw, _) = regions[k]; H, W = im.shape[:2]
    faces = [np.array([[x * bw / 2 + rx0, y * bh / 2 + ry0] for x, y in f]) for f in fm[os.path.basename(p)]]
    if not faces: raise SystemExit(f'{k}: no face found')
    yaw = lambda P: abs((P[1, 0] - (P[234, 0] + P[454, 0]) / 2) / max(1, abs(P[454, 0] - P[234, 0])))
    front = [P for P in faces if yaw(P) < .25] or faces
    front.sort(key=lambda P: (int(P[:, 1].min() // (.22 * H)), P[:, 0].mean())); P = front[0]
    top, chin = P[10, 1], P[152, 1]; fh = chin - top; ch = fh * 2.05; cw = ch * .8; cx = (P[234, 0] + P[454, 0]) / 2
    x0, y0 = int(round(cx - cw / 2)), int(round(top - fh * .62)); cw, ch = int(round(cw)), int(round(ch))
    canvas = np.full((ch, cw, 3), 255, np.uint8)
    sx0, sy0, sx1, sy1 = max(0, x0), max(0, y0), min(W, x0 + cw), min(H, y0 + ch)
    canvas[sy0 - y0:sy1 - y0, sx0 - x0:sx1 - x0] = im[sy0:sy1, sx0:sx1]
    pad = np.ones((ch, cw), bool); pad[sy0 - y0:sy1 - y0, sx0 - x0:sx1 - x0] = False   # areas we filled, never part of the person
    g = cv2.cvtColor(canvas, cv2.COLOR_BGR2GRAY).astype(float)
    isline = lambda v: v.std() < 15 and (v < 246).mean() > .85      # remove tile borders that leak into the crop
    for y in range(int(ch * .3)):
        if isline(g[y]): canvas[:y + 4] = 255; pad[:y + 4] = True
    for y in range(int(ch * .75), ch):
        if isline(g[y]): canvas[y - 3:] = 255; pad[y - 3:] = True; break
    for x in range(int(cw * .2)):
        if isline(g[:, x]): canvas[:, :x + 4] = 255; pad[:, :x + 4] = True
    for x in range(int(cw * .8), cw):
        if isline(g[:, x]): canvas[:, x - 3:] = 255; pad[:, x - 3:] = True; break
    # white out neighbouring tiles: keep only the connected non-white blob that contains the face
    nonwhite = canvas.min(axis=2) < 244
    lab, _ = nd.label(nd.binary_closing(nonwhite, iterations=2))
    fy, fx = int(P[1, 1] - y0), int(P[1, 0] - x0)
    if 0 <= fy < ch and 0 <= fx < cw and lab[fy, fx] > 0:
        other = (lab != lab[fy, fx]) & nonwhite; canvas[other] = 255; pad |= nd.binary_dilation(other, iterations=3)
    # rows below the tile (pure padding) should not keep a hard white band: grow the pad through edge-touching white
    np.save(os.path.join(tempfile.gettempdir(), f'pad_{k}.npy'), cv2.resize(pad.astype(np.uint8), (640, 800), interpolation=cv2.INTER_NEAREST))
    out = cv2.resize(canvas, (640, 800), interpolation=cv2.INTER_LANCZOS4)
    bl = cv2.GaussianBlur(out, (0, 0), 1.2); out = cv2.addWeighted(out, 1.35, bl, -.35, 0)
    cv2.imwrite(os.path.join(OUT, f'{k}.jpg'), out, [cv2.IMWRITE_JPEG_QUALITY, 90]); crops[k] = os.path.join(OUT, f'{k}.jpg')
    print(k, 'portrait', f'yaw={yaw(P):.2f}')

# ---- 4: landmarks on the final portrait
fm2 = facemesh([crops[k] for k in keys])
for k in keys:
    f = fm2[os.path.basename(crops[k])]
    if not f: raise SystemExit(f'{k}: no face on the final portrait')
    json.dump([[round(x, 4), round(y, 4)] for x, y in f[0]], open(os.path.join(OUT, f'{k}.json'), 'w'))

# ---- 3: cut-outs
from rembg import remove, new_session
sess = new_session('isnet-general-use')
for k in keys:
    rgb = np.asarray(Image.open(crops[k]).convert('RGB'), np.float32); Hh, Ww = rgb.shape[:2]
    if k in colorkey:                                   # colour-key fallback for big hair or veils
        d = 255 - rgb.min(axis=2); a = np.clip((d - 7) / 38, 0, 1)
        body = nd.binary_erosion(nd.binary_fill_holes(nd.binary_closing(a > .5, iterations=3)), iterations=6)
        a = np.maximum(a, body.astype(np.float32))
    else:                                               # rembg matte, then firmed against the white backdrop
        m = np.asarray(remove(Image.open(crops[k]).convert('RGB'), session=sess).convert('RGBA'), np.float32)[..., 3] / 255
        mn = rgb.min(axis=2); nonwhite = np.clip((255 - mn - 8) / 22, 0, 1)
        a = np.maximum(m, nonwhite * nd.binary_dilation(m > .15, iterations=14))
    white = rgb.min(axis=2) >= 246; lab, _ = nd.label(white)
    edge = np.unique(np.concatenate([lab[0], lab[-1], lab[:, 0], lab[:, -1]])); edge = edge[edge > 0]
    a[np.isin(lab, edge) & (a < .6 if k not in colorkey else True)] = 0
    padm = np.load(os.path.join(tempfile.gettempdir(), f'pad_{k}.npy')).astype(bool)
    a[nd.binary_dilation(padm, iterations=2)] = 0
    a = nd.gaussian_filter(a, .6)
    # defringe: pull the white out of soft edge pixels, tighten the matte, fade the shoulders at the sides
    kk = np.clip(a, .04, 1)[..., None]; F = np.clip((rgb - (1 - kk) * 255) / kk, 0, 255)
    solid = a > .92; idx = nd.distance_transform_edt(~solid, return_distances=False, return_indices=True); near = rgb[idx[0], idx[1]]
    w = np.clip((a - .15) / .6, 0, 1)[..., None]; rgb2 = np.where((a < .99)[..., None], F * w + near * (1 - w), rgb)
    a2 = np.clip((a - .12) / .88, 0, 1); a2 = np.minimum(a2, nd.grey_erosion(a2, size=(2, 2)) * .5 + a2 * .5)
    x = np.arange(Ww); side = np.clip(np.minimum(x, Ww - 1 - x) / 70, 0, 1); y = np.arange(Hh); low = np.clip((y - Hh * .55) / (Hh * .25), 0, 1)
    a2 *= 1 - (1 - side[None, :]) * low[:, None]
    n = int(a2.shape[0] * .07); a2[-n:] *= np.linspace(1, 0, n)[:, None]   # fade out the bottom edge so no hard line shows on the stage
    Image.fromarray(np.dstack([rgb2, a2 * 255]).clip(0, 255).astype(np.uint8), 'RGBA').save(os.path.join(OUT, f'{k}.webp'), 'WEBP', quality=88, method=6)
    print(k, 'cut-out', os.path.getsize(os.path.join(OUT, f'{k}.webp')) // 1024, 'KB')
