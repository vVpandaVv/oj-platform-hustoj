"""Read-only checks for the disjoint Arduino visual contribution."""
from pathlib import Path
import hashlib
import json
import math
import xml.etree.ElementTree as ET
from PIL import Image, ImageChops

ROOT = Path(__file__).resolve().parents[2]
BOOK = ROOT / 'readcontents-content/arduino-physical-computing'


def sha(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def utf8(path):
    data = path.read_bytes()
    assert not data.startswith(b'\xef\xbb\xbf'), path
    return data.decode('utf-8', errors='strict')


checks = []


def check(label, actual, expected, tol=0):
    assert (abs(actual-expected) <= tol if tol else actual == expected), (label, actual, expected)
    checks.append({'check': label, 'actual': actual, 'expected': expected, 'pass': True})


def crc(data, width, poly, initial):
    out = initial
    for b in data:
        out ^= b
        for _ in range(8):
            out = (out >> 1) ^ (poly if out & 1 else 0)
    return out & ((1 << width)-1)


def signed(v, width):
    return v-(1 << width) if v & (1 << (width-1)) else v


cat_path = BOOK / 'images-17-24.json'
cat = json.loads(utf8(cat_path))['images']
urls = [a['url'] for a in cat]
check('catalog count', len(cat), 41)
check('unique URLs', len(set(urls)), len(urls))
check('unique IDs', len({a['id'] for a in cat}), len(cat))
assets = []
for a in cat:
    path = ROOT / a['sourcePath']
    assert path.is_file() and a['url'].startswith('assets/visuals/ard17-24-')
    assert path.suffix in {'.png', '.jpg', '.webp'}
    with Image.open(path) as image:
        image.load()
        assert min(image.size) >= 900, (path, image.size)
        diff = ImageChops.difference(image.convert('RGB'), Image.new('RGB', image.size, 'white'))
        assert diff.getbbox(), path
        assets.append({'id': a['id'], 'sourcePath': a['sourcePath'], 'sha256': sha(path), 'width': image.width, 'height': image.height, 'bytes': path.stat().st_size})

chapters, lessons, used = [], [], []
for n in range(17, 25):
    path = BOOK / 'chapters' / f'{n}.xml'
    root = ET.fromstring(utf8(path))
    chapter_refs = []
    for lesson in root.findall('lesson'):
        refs = [r.attrib['url'] for r in lesson.findall('image-ref')]
        assert refs and all(r in urls for r in refs), lesson.attrib['id']
        assert lesson[0].tag == 'p', lesson.attrib['id']
        used += refs
        chapter_refs += refs
        lessons.append({'id': lesson.attrib['id'], 'pCount': len(lesson.findall('p')), 'codeCount': len(lesson.findall('code')), 'newImages': refs})
    chapters.append({'file': path.relative_to(ROOT).as_posix(), 'sha256': sha(path), 'lessonCount': len(root.findall('lesson')), 'imageRefs': len(chapter_refs)})
check('covered lessons', len(lessons), 32)
check('reference count', len(used), 41)
check('no orphan asset', set(used) == set(urls), True)
check('PNG diagrams', sum(a['sourcePath'].endswith('.png') for a in cat), 36)
check('real photos', sum(a['sourcePath'].endswith('.jpg') for a in cat), 5)
for old, new in [('readcontents-content/information-science/assets/media/9-2-01/dht22-sensor-module.jpg', '_shared/reading-media/ard17-24-dht22-photo.jpg'), ('readcontents-content/information-science/assets/media/9-2-01/hc-sr04-sensor-module.jpg', '_shared/reading-media/ard17-24-hc-sr04-photo.jpg')]:
    check('unchanged photo bytes '+Path(new).name, sha(ROOT/old), sha(ROOT/new))

check('SPI A6 MSB first', f'{0xA6:08b}', '10100110')
check('SPI 3C MSB first', f'{0x3C:08b}', '00111100')
check('SPI FF9C signed', signed(0xFF9C, 16), -100)
check('SPI temperature', signed(0xFF9C, 16)*.01, -1.0)
check('SPI clocks with guards us', 5*8+2+1, 43)
check('RC70 1nF us', -4700*1e-9*math.log(.3)*1e6, 5.6586721803, 1e-9)
check('RC70 10nF us', -4700*10e-9*math.log(.3)*1e6, 56.5867218033, 1e-9)
check('pullup LOW current mA', 5/4700*1000, 1.063829787, 1e-9)
check('DHT humidity percent', 0x022B*.1, 55.5)
check('DHT signed magnitude C', -(0x807B & 0x7FFF)*.1, -12.3, 1e-12)
check('DHT checksum', sum([2, 43, 128, 123]) % 256, 0x28)
check('DS18B20 CRC8', crc(bytes.fromhex('91 01 4B 46 7F FF 0C 10'), 8, 0x8C, 0), 0x70)
check('DS18B20 temperature', 0x0191/16, 25.0625)
check('DS18B20 negative', signed(0xFF5E, 16)/16, -10.125)
check('ultrasonic cm', .001*340/2*100, 17, 1e-12)
check('RS485 differential', [3-1, 4-2], [2, 2])
check('RS485 common', [(3+1)/2, (4+2)/2], [2, 3])
check('parallel termination ohm', 1/(1/120+1/120), 60)
check('Modbus CRC', crc(bytes.fromhex('01 03 00 00 00 02'), 16, 0xA001, 0xFFFF), 0x0BC4)
check('RTU gap ms', 3.5*11/9600*1000, 4.0104166667, 1e-9)
check('CAN A bits', f'{0x120:011b}', '00100100000')
check('CAN B bits', f'{0x128:011b}', '00100101000')
check('CAN first difference bit', 10-next(i for i,(a,b) in enumerate(zip(f'{0x120:011b}', f'{0x128:011b}')) if a != b), 3)
check('torn count', 0x01FF, 511)
check('ring usable capacity', 4-1, 3)
check('queue net growth per second', 100-60, 40)
check('millis elapsed across wrap', (0x20-0xFFFFFFF0) % (1<<32), 48)
check('wrapped deadline', (0xFFFFFFF0+40) % (1<<32), 0x18)
check('watchdog model elapsed', 400-100, 300)
check('TMP102 count', signed(0xE700 >> 4, 12), -400)
check('TMP102 C', signed(0xE700 >> 4, 12)*.0625, -25)
check('TMP102 accepted boundary', [-40/.0625, 125/.0625], [-640, 2000])
check('EEPROM 1s hours', 100000/3600, 27.7777777778, 1e-9)
check('EEPROM 60s days', 100000*60/86400, 69.4444444444, 1e-9)
check('PWM duty', 100/400, .25)
check('PWM mean voltage', 5*.25, 1.25)
check('power 0.2A', [5-.2, .2*.2], [4.8, .04000000000000001])
check('power 0.5A', [5-.5, .5*.5], [4.5, .25])
check('unsigned TMP error C', 3696*.0625, 231)
check('OPT3001 field bits', f'{0x23E8:016b}', '0010001111101000')
check('OPT3001 lux', .01*(2**2)*1000, 40)
check('OPT3001 exponent increment', .01*(2**3)*1000, 80)
check('calibration residual', 60*1.1-65, 1, 1e-12)
check('valid mean', (44+88+22)/3, 51.3333333333, 1e-9)
check('zero injected mean', (44+88+22)/4, 38.5)
x = 20
trajectory = [x]
for u in [160, 96, 70, 0]:
    x += .2*(20+.5*u-x)
    trajectory.append(round(x, 6))
check('feedback trajectory', trajectory, [20, 36, 42.4, 44.92, 39.936])
for p in [cat_path, ROOT/'_shared/reading-media/ard17-24-diagrams.py', Path(__file__).resolve()]:
    utf8(p)
print(json.dumps({'status': 'pass', 'checkCount': len(checks), 'checks': checks, 'catalogSha256': sha(cat_path), 'generatorSha256': sha(ROOT/'_shared/reading-media/ard17-24-diagrams.py'), 'verifierSha256': sha(Path(__file__).resolve()), 'chapters': chapters, 'lessons': lessons, 'assets': assets}, ensure_ascii=False))
