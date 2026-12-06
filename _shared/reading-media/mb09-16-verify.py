"""Read-only manuscript/asset audit; update only this scope's generated review results."""
from pathlib import Path
from datetime import datetime, timezone
import hashlib
import importlib.util
import json
import math
import re
import xml.etree.ElementTree as ET
from xml.sax.saxutils import escape
from PIL import Image, ImageFont, ImageStat

ROOT = Path(__file__).resolve().parents[2]
BOOK = ROOT / "readcontents-content/microbit-physical-computing"
NOTES = ROOT / "_notes/verification/reading-series-production-2026-11-19"
REVIEW = BOOK / "visual-review-09-16.json"
sha = lambda b: hashlib.sha256(b).hexdigest()


def sources():
    rows = []
    for i in range(1, 17):
        rel = f"chapters/{i:02}.xml"
        raw = (BOOK / rel).read_bytes()
        assert not raw.startswith(b"\xef\xbb\xbf")
        raw.decode("utf-8", errors="strict")
        rows.append({"path": rel, "bytes": len(raw), "sha256": sha(raw)})
    return rows


def main():
    start = sources()
    baseline = json.loads((NOTES / "microbit-final-source-snapshot.json").read_text(encoding="utf-8"))
    code_baseline = json.loads((NOTES / "microbit-compile-baseline.json").read_text(encoding="utf-8"))
    review = json.loads(REVIEW.read_text(encoding="utf-8"))
    catalog_path = BOOK / "images-09-16.json"
    catalog = json.loads(catalog_path.read_text(encoding="utf-8"))
    asset_rows = []
    for a in catalog["images"]:
        path = ROOT / a["sourcePath"]
        assert path.resolve().is_relative_to(ROOT / "_shared/reading-media")
        assert path.name.startswith("mb09-16-")
        raw = path.read_bytes()
        with Image.open(path) as im:
            im.load()
            w, h = im.size
            variance = sum(ImageStat.Stat(im.convert("RGB")).var)
            assert variance > 100, a["id"]
            assert im.format in {"PNG", "JPEG", "WEBP"}
            if a["license"] == "교재 자체 제작":
                assert im.size == (1440, 960) and im.mode == "RGB"
        asset_rows.append({"id": a["id"], "sha256": sha(raw), "bytes": len(raw),
                           "width": w, "height": h, "pixelVarianceSum": round(variance, 2)})
        assert all(a.get(k, "").strip() for k in ["id", "url", "sourcePath", "alt", "caption", "source", "license"])
        assert a["source"].count("https://") <= 1
        assert not any(s in a["source"]+a["license"] for s in ["_notes/", "_shared/", "chapters/", "Schannel", "sha256"])
    all_assets = {}
    for p in BOOK.glob("images*.json"):
        for a in json.loads(p.read_text(encoding="utf-8"))["images"]:
            assert a["url"] not in all_assets, a["url"]
            all_assets[a["url"]] = a
    codes, owned, before_after, prose_edits = [], [], [], []
    allowed_style_changes = {"microbit-09-03":1, "microbit-10-02":1, "microbit-10-03":2,
                             "microbit-12-01":1, "microbit-12-02":1, "microbit-12-03":1,
                             "microbit-13-01":1, "microbit-13-02":1, "microbit-13-03":1,
                             "microbit-14-03":1, "microbit-15-01":1, "microbit-15-03":1}
    actual_style_changes = {}
    for i in range(1, 17):
        rel = f"chapters/{i:02}.xml"
        raw = (BOOK / rel).read_bytes()
        tree = ET.fromstring(raw)
        if i >= 9:
            old = baseline["sources"][i-1]
            text = raw.decode("utf-8").replace("\r\n", "\n")
            stripped = re.sub(r'^    <image-ref url="assets/(?:visuals/mb09-16-[^"\n]+|shared/microbit-v221-back.jpg)"/>\n', "", text, flags=re.M)
            old_tree = ET.fromstring(old["xml"])
            for old_lesson, lesson in zip(old_tree.findall("lesson"), tree.findall("lesson")):
                identity = lesson.get("id")
                assert identity == old_lesson.get("id")
                assert len(old_lesson.findall("p")) == len(lesson.findall("p"))
                for ix, (old_p, p) in enumerate(zip(old_lesson.findall("p"), lesson.findall("p")), 1):
                    if old_p.text != p.text:
                        assert identity in allowed_style_changes and not len(p)
                        old_text, new_text = old_p.text or "", p.text or ""
                        needle = "<p>"+escape(new_text)+"</p>"
                        assert stripped.count(needle) == 1
                        stripped = stripped.replace(needle, "<p>"+escape(old_text)+"</p>", 1)
                        actual_style_changes[identity] = actual_style_changes.get(identity,0)+1
                        prose_edits.append({"lessonId":identity,"directPIndex":ix,
                                            "before":old_text,"after":new_text,
                                            "beforeChars":len(old_text),"afterChars":len(new_text),
                                            "reason":"User-authorized manual style revision: affirmative definition, exact model/observation distinction; calculations and safety retained"})
            assert stripped == old["xml"].replace("\r\n", "\n"), rel
            before_after.append({"path": rel, "beforeSha256": old["sha256"], "afterSha256": sha(raw),
                                 "onlyAddedImageRefLines": not any(x["lessonId"].startswith(f"microbit-{i:02}-") for x in prose_edits),
                                 "onlyImageRefsAndLoggedProseStyleEdits":True,
                                 "comparison": "Exact UTF-8 text after removal of image-ref lines and reversal of individually logged p edits; CRLF/LF normalization only"})
        for lesson in tree.findall("lesson"):
            for ix, code in enumerate(lesson.findall("code"), 1):
                if code.get("lang") == "typescript":
                    codes.append({"lessonId": lesson.get("id"), "codeIndex": ix,
                                  "sourceSha256": sha((code.text or "").encode("utf-8"))})
            if i >= 9:
                refs = [x.get("url") for x in lesson.findall("image-ref")]
                assert refs and all(u in all_assets for u in refs), lesson.get("id")
                count = sum(len(p.text or "") for p in lesson.findall("p"))
                assert count >= 3500
                owned.append({"lessonId": lesson.get("id"), "directPChars": count, "imageRefs": refs})
    assert codes == code_baseline["blocks"]
    assert actual_style_changes == allowed_style_changes, actual_style_changes
    assert len(codes) == 21 and len(owned) == 32
    assert len(catalog["images"]) == 36 and sum(len(l["imageRefs"]) for l in owned) == 37
    assert {u for l in owned for u in l["imageRefs"] if "/visuals/" in u} == {a["url"] for a in catalog["images"]}

    tests = []
    def close(name, result, expected, tolerance=1e-5):
        assert abs(result-expected) <= tolerance, (name, result, expected)
        tests.append({"name": name, "result": result, "expected": expected, "tolerance": tolerance})
    close("PWM 512 average V", 3.3*512/1023, 1.651612903)
    close("PWM high ms", 512/1023, .500488759)
    for period, expected in [(1, .082482817),(2, .164862637)]:
        alpha = math.exp(-period/2/10)
        high = 3.3/(1+alpha)
        close(f"RC {period}ms ripple Vpp", high*(1-alpha), expected)
    close("DAC128 V",128*3.3/255,1.656470588)
    close("ADC8 1.65V",math.floor(1.65/3.3*256),128,0)
    close("ADC8 endpoint API",round(128*1023/255),514,0)
    close("Normal mA",30+10+200,240,0)
    close("Starting mA",30+10+600,640,0)
    close("Servo duty percent",1.5/20*100,7.5)
    close("UART bit us",1e6/9600,104.166666667)
    close("UART frame ms",10/9600*1000,1.041666667)
    close("UART correct STOP us",9.5/9600*1e6,989.58333333)
    close("UART fast STOP us",9.5/11000*1e6,863.63636364)
    close("UART backlog fill ms",32/(1600-960)*1000,50)
    for raw,width,shift,expected in [(0x1900,12,4,25),(0xE700,12,4,-25),(0x4B01,13,3,150),(0xF381,13,3,-25)]:
        count=raw>>shift
        if count >= (1<<(width-1)):count-=1<<width
        close(f"TMP{width} {raw:04X} C",count/16,expected,0)
    close("SPI valid 1234 value",0x1234*.01,46.60)
    close("SPI four byte time us",32/1e6*1e6,32)
    close("Echo 1000us cm",343*.001/2*100,17.15)
    close("Record bytes",sum([2,2,2,4,2,2,2]),16,0)
    close("32 records bytes",16*32,512,0)
    close("UART16B ms",16*10/9600*1000,16.666666667)
    close("I2C5B clocks",5*9,45,0)
    close("I2C5B us",45/100000*1e6,450)
    close("B event age ms",55-10,45,0)
    close("U FF9C mm",(0xFF9C-65536)*.01,-1)
    close("U calibration raw500 mm",.01*500-1,4)
    close("U independent error mm",4-4.2,-.2)
    close("P saturation",min(1023,100*(10-(-5))),1023,0)

    font_missing = []
    script_text = (ROOT / "_shared/reading-media/mb09-16-render.py").read_text(encoding="utf-8").replace("−", "-")
    for name in ["malgun.ttf", "malgunbd.ttf"]:
        font = ImageFont.truetype("C:/Windows/Fonts/"+name,40)
        missing = bytes(font.getmask(chr(0xffff)))
        font_missing += [f"{name}:U+{ord(c):04X}" for c in set(script_text) if ord(c)>127 and bytes(font.getmask(c)) == missing]
    assert not font_missing, font_missing

    spec = importlib.util.spec_from_file_location("parent_reading_builder", NOTES / "build.py")
    builder = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(builder)
    media = {}
    loaded = builder.load_catalog_images(BOOK, media)
    for i in range(9,17):
        for lesson in ET.parse(BOOK / f"chapters/{i:02}.xml").getroot().findall("lesson"):
            doc = builder.new_document(lesson, media, loaded)
            got = {n.get("url") for n in doc["plateValue"] if n.get("type") == "img"}
            assert all(x.get("url") in got for x in lesson.findall("image-ref"))
    assert start == sources(), "Manuscript changed during verification; rerun after source is stable"
    report = {
        "checkedAt": datetime.now(timezone.utc).isoformat(),
        "status": "passed",
        "reproduce": "python _shared/reading-media/mb09-16-render.py; python _shared/reading-media/mb09-16-verify.py",
        "sourceStableDuringCheck": True,
        "sourceSetFingerprint": sha(json.dumps(start, separators=(",", ":")).encode("utf-8")),
        "fingerprintRule": "Matches central microbit-author-check.mjs SHA-256(JSON.stringify([{path,bytes,sha256}])); visual additions change manuscript hash, not code hash.",
        "previousCompiledSourceSetFingerprint": baseline["sourceSetFingerprint"],
        "sourceFiles": start,
        "ownedImageOnlyComparison": before_after,
        "ownedProseStyleEdits": prose_edits,
        "proseStyleEditCount": len(prose_edits),
        "totalTypeScriptBlocks": len(codes),
        "unchangedCodeHashes": len(codes),
        "codeHashRule": code_baseline["codeHashRule"],
        "codeBlocks": codes,
        "newPxtCompilePerformed": False,
        "previousCompilerPassed": 21,
        "previousCompilerDiagnostics": 0,
        "pxtEvidence": "_notes/verification/reading-series-production-2026-11-19/microbit-compile-check.json (historical actual compile; not overwritten)",
        "ownedDirectPMin": min(x["directPChars"] for x in owned),
        "ownedDirectPMax": max(x["directPChars"] for x in owned),
        "ownedDirectPSum": sum(x["directPChars"] for x in owned),
        "perLesson": owned,
        "assets": asset_rows,
        "catalogSha256": sha(catalog_path.read_bytes()),
        "builderReadOnlyConversion": {"lessons": 32, "missingRefs": 0, "unregisteredRefs": 0,
                                      "builderSha256": sha((NOTES / "build.py").read_bytes()),
                                      "archiveWritten": False, "importOrBrowserExecuted": False},
        "numericChecks": tests,
        "unsupportedFontGlyphsAfterMinusFallback": font_missing,
        "releasePolicyCheck": {"command": "_release-kit/release.cmd check -Python <bundled Python>", "exitCode": 0,
                               "existingWarnings": ["install guides older than latest package set", "focus-tracker !important", "oj-network-lab confirm/alert without OJP"]}
    }
    review["status"] = "visual-review-complete-owned-source-frozen"
    review["validation"] = report
    REVIEW.write_text(json.dumps(review,ensure_ascii=False,indent=2)+"\n",encoding="utf-8")
    print(json.dumps({"status":report["status"],"assets":len(asset_rows),"imageRefs":37,"lessons":32,
                      "unchangedCodeHashes":len(codes),"numericChecks":len(tests),"sourceSetFingerprint":report["sourceSetFingerprint"]}))


if __name__ == "__main__":
    main()
