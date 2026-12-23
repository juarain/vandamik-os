"""raw/*.png + guides.json  →  Panduan/public/assets/guides/*.webp + Panduan/database/guides.json"""
import json, os, shutil, sys
from PIL import Image

src, app = sys.argv[1:3]
data = json.load(open(src + '/guides.json', encoding='utf-8'))
out = app + '/public/assets/guides'
shutil.rmtree(out, ignore_errors=True)
os.makedirs(out, exist_ok=True)
total = 0
for g in data['guides']:
    for s in g['steps']:
        if not s['photo']:
            continue
        name = s['photo'][2:]
        im = Image.open(f'{src}/raw/{name}.png').convert('RGB')
        im = im.resize((630, round(im.height * 630 / im.width)), Image.LANCZOS)
        im.save(f'{out}/{name}.webp', quality=78, method=6)
        total += os.path.getsize(f'{out}/{name}.webp')
with open(app + '/database/guides.json', 'w', encoding='utf-8', newline='\n') as f:
    json.dump(data, f, ensure_ascii=False, indent=1)
    f.write('\n')
print(len(data['guides']), 'panduan,', round(total / 1024), 'KB gambar')
