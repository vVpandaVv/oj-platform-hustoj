"""OJ 플러그인 개발 문서 생성기.

원본: docs/dev-specs/<id>/spec.json (공통 목차는 _build/common.json)
출력: docs/dev-specs/<id>/<id>-dev-spec.html, <id>-dev-spec.docx, docs/dev-specs/index.html

사용:
  python docs/dev-specs/_build/build.py validate <id>   원본 검사만
  python docs/dev-specs/_build/build.py build <id>      검사 후 html·docx 생성
  python docs/dev-specs/_build/build.py html [id]       검사 후 HTML만 생성 (생략하면 전체)
  python docs/dev-specs/_build/build.py all             전체 생성 + 색인
  python docs/dev-specs/_build/build.py index           색인만 생성
"""
import html
import json
import math
import os
import re
import sys

HERE = os.path.dirname(os.path.abspath(__file__))
ROOT = os.path.dirname(HERE)  # docs/dev-specs
REPO = os.path.dirname(os.path.dirname(ROOT))
COMMON = json.load(open(os.path.join(HERE, "common.json"), encoding="utf-8"))
BLOCK_KEYS = {"h3", "h4", "p", "ul", "ol", "table", "code", "note"}
HANGUL_ESC = re.compile(r"\\u(?:[aA][c-fC-F]|[bBcC][0-9a-fA-F]|[dD][0-7])[0-9a-fA-F]{2}")


def write_text(path, text):
    os.makedirs(os.path.dirname(path), exist_ok=True)
    with open(path, "w", encoding="utf-8", newline="\n") as f:
        f.write(text)


def load_spec(pid):
    path = os.path.join(ROOT, pid, "spec.json")
    raw = open(path, "rb").read()
    if raw.startswith(b"\xef\xbb\xbf"):
        raise SystemExit(f"{path}: BOM이 있습니다. UTF-8(BOM 없음)으로 저장하세요.")
    text = raw.decode("utf-8")
    if HANGUL_ESC.search(text):
        raise SystemExit(f"{path}: 한글 유니코드 이스케이프가 있습니다. 실제 한글로 저장하세요.")
    return json.loads(text)


def validate(spec, pid):
    errs = []
    for k in ("id", "title", "version", "kind", "source", "mainFile", "summary", "chapters"):
        if not spec.get(k):
            errs.append(f"필수 항목 없음: {k}")
    if spec.get("id") != pid:
        errs.append(f"id가 폴더명과 다릅니다: {spec.get('id')} != {pid}")
    if spec.get("kind") not in ("core", "addon", "variant"):
        errs.append("kind는 core/addon/variant 중 하나")
    if "wordLayout" in spec:
        layout = spec["wordLayout"]
        if not isinstance(layout, dict) or set(layout) - {"compactEnd"} or (
            "compactEnd" in layout and not isinstance(layout["compactEnd"], bool)
        ):
            errs.append("wordLayout은 선택적 compactEnd 불리언만 지원합니다")
    chs = spec.get("chapters", {})
    for ch in COMMON["chapters"]:
        blocks = chs.get(ch["id"])
        if not isinstance(blocks, list) or not blocks:
            errs.append(f"장 없음: {ch['id']}")
            continue
        h3 = [b["h3"] for b in blocks if isinstance(b, dict) and "h3" in b]
        if h3 != ch["sections"]:
            errs.append(f"{ch['id']}: h3 순서가 공통 목차와 다릅니다. 기대 {ch['sections']} / 실제 {h3}")
        if not (isinstance(blocks[0], dict) and "h3" in blocks[0]):
            errs.append(f"{ch['id']}: 첫 블록은 h3이어야 합니다")
        for i, b in enumerate(blocks):
            if not isinstance(b, dict) or len(set(b) & BLOCK_KEYS) != 1:
                errs.append(f"{ch['id']}[{i}]: 블록 키는 {sorted(BLOCK_KEYS)} 중 정확히 하나")
                continue
            if "keepWithNext" in b and ("p" not in b or not isinstance(b["keepWithNext"], bool)):
                errs.append(f"{ch['id']}[{i}]: keepWithNext는 p 블록의 불리언이어야 합니다")
            if "table" in b:
                t = b["table"]
                head = t.get("head") or []
                if not head:
                    errs.append(f"{ch['id']}[{i}]: table.head 없음")
                elif any(not str(label).strip() for label in head):
                    errs.append(f"{ch['id']}[{i}]: 표 머리글에 빈 항목이 있습니다")
                if "columnWeights" in t:
                    weights = t["columnWeights"]
                    if not isinstance(weights, list) or len(weights) != len(head) or any(
                        isinstance(w, bool) or not isinstance(w, (int, float)) or not math.isfinite(w) or w <= 0
                        for w in weights
                    ):
                        errs.append(f"{ch['id']}[{i}]: columnWeights는 열 수와 같은 길이의 양수 배열이어야 합니다")
                for r, row in enumerate(t.get("rows") or []):
                    if len(row) != len(head):
                        errs.append(f"{ch['id']}[{i}] 행 {r}: 열 수 {len(row)} != {len(head)}")
            if ("ul" in b or "ol" in b) and not isinstance(b.get("ul", b.get("ol")), list):
                errs.append(f"{ch['id']}[{i}]: ul/ol은 배열")
    extra = set(chs) - {c["id"] for c in COMMON["chapters"]}
    if extra:
        errs.append(f"공통 목차에 없는 장: {sorted(extra)}")
    ev = chs.get("evidence", [])
    paths = []
    for b in ev:
        if "table" in b:
            paths += [row[0] for row in b["table"].get("rows", [])]
    missing = [p for p in paths if not os.path.exists(os.path.join(REPO, p.strip("`").split("#")[0].split(":")[0]))]
    if not paths:
        errs.append("evidence: 근거 파일 표가 비었습니다 (첫 열 = 저장소 기준 경로)")
    if missing:
        errs.append(f"evidence: 존재하지 않는 경로 {len(missing)}개: {missing[:8]}")
    return errs


# ---------- 인라인 서식 ----------
INLINE = re.compile(r"(`[^`]+`|\*\*[^*]+\*\*)")


def inline_html(text):
    out = []
    for part in INLINE.split(str(text)):
        if part.startswith("`") and part.endswith("`") and len(part) > 1:
            out.append("<code>" + html.escape(part[1:-1]) + "</code>")
        elif part.startswith("**") and part.endswith("**") and len(part) > 3:
            out.append("<strong>" + html.escape(part[2:-2]) + "</strong>")
        else:
            out.append(html.escape(part))
    return "".join(out)


# ---------- HTML ----------
CSS = """
:root{--bg:#fff;--fg:#1d1d1f;--muted:#6e6e73;--line:#d2d2d7;--soft:#f5f5f7;--accent:#0066cc;--note:#fff8e1;--code:#f2f2f5}
@media (prefers-color-scheme:dark){:root{--bg:#1c1c1e;--fg:#f5f5f7;--muted:#a1a1a6;--line:#3a3a3c;--soft:#2c2c2e;--accent:#4da3ff;--note:#3a3220;--code:#2a2a2d}}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--fg);font:15px/1.65 "Malgun Gothic","Apple SD Gothic Neo",system-ui,sans-serif}
.layout{display:grid;grid-template-columns:270px minmax(0,1fr);min-height:100vh}
nav.toc{position:sticky;top:0;height:100vh;overflow:auto;padding:20px 16px;border-right:1px solid var(--line);background:var(--soft);font-size:13.5px}
nav.toc a{color:var(--fg);text-decoration:none;display:block;padding:2px 0}
nav.toc a:hover{color:var(--accent)}
nav.toc ol{padding-left:18px;margin:4px 0}
nav.toc ol ol{font-size:12.5px;color:var(--muted)}
nav.toc .back{margin-bottom:12px;display:inline-block;color:var(--accent)}
main{padding:32px 48px 80px;max-width:1100px;min-width:0;overflow-wrap:anywhere}
h1{font-size:28px;margin:0 0 6px}
h2{font-size:22px;margin:44px 0 12px;padding-top:12px;border-top:2px solid var(--line)}
h3{font-size:17px;margin:28px 0 8px}
h4{font-size:15px;margin:18px 0 6px;color:var(--muted)}
.summary{font-size:16px;color:var(--muted);margin:0 0 18px}
table{border-collapse:collapse;width:100%;margin:10px 0 16px;font-size:13.5px}
th,td{border:1px solid var(--line);padding:6px 8px;vertical-align:top;text-align:left}
th{background:var(--soft)}
.tw{overflow-x:auto}
.tw table{min-width:640px}
caption{caption-side:top;text-align:left;color:var(--muted);font-size:13px;padding-bottom:4px}
code{font-family:Consolas,"D2Coding",monospace;font-size:.9em;background:var(--code);padding:1px 4px;border-radius:4px;overflow-wrap:anywhere}
pre{background:var(--code);padding:12px 14px;border-radius:8px;overflow-x:auto;font-size:12.5px;line-height:1.5}
pre code{background:none;padding:0;overflow-wrap:normal}
.note{background:var(--note);border-left:4px solid #e0a800;padding:8px 12px;border-radius:4px;margin:10px 0}
.meta td:first-child{width:160px;color:var(--muted)}
@media (max-width:820px){.layout{grid-template-columns:minmax(0,1fr)}nav.toc{position:static;height:auto;border-right:0;border-bottom:1px solid var(--line)}main{padding:20px 16px 60px}}
@media print{nav.toc{display:none}.layout{display:block}main{max-width:none}}
"""


def blocks_html(blocks, cnum, counters):
    out = []
    for b in blocks:
        if "h3" in b:
            counters[0] += 1
            counters[1] = 0
            out.append(f'<h3 id="s{cnum}-{counters[0]}">{cnum}.{counters[0]} {html.escape(b["h3"])}</h3>')
        elif "h4" in b:
            counters[1] += 1
            out.append(f'<h4>{cnum}.{counters[0]}.{counters[1]} {html.escape(b["h4"])}</h4>')
        elif "p" in b:
            out.append(f"<p>{inline_html(b['p'])}</p>")
        elif "note" in b:
            out.append(f'<div class="note">{inline_html(b["note"])}</div>')
        elif "ul" in b or "ol" in b:
            tag = "ul" if "ul" in b else "ol"
            out.append(f"<{tag}>" + "".join(f"<li>{inline_html(x)}</li>" for x in b[tag]) + f"</{tag}>")
        elif "code" in b:
            out.append(f"<pre><code>{html.escape(b['code'])}</code></pre>")
        elif "table" in b:
            t = b["table"]
            cap = f"<caption>{inline_html(t['caption'])}</caption>" if t.get("caption") else ""
            head = "".join(f"<th>{inline_html(h)}</th>" for h in t["head"])
            rows = "".join("<tr>" + "".join(f"<td>{inline_html(c)}</td>" for c in r) + "</tr>" for r in t.get("rows", []))
            cols = ""
            layout = ""
            if t.get("columnWeights"):
                weights = t["columnWeights"]
                cols = "<colgroup>" + "".join(f'<col style="width:{w / sum(weights) * 100:.4f}%">' for w in weights) + "</colgroup>"
                layout = ' style="table-layout:fixed"'
            out.append(f'<div class="tw"><table{layout}>{cap}{cols}<thead><tr>{head}</tr></thead><tbody>{rows}</tbody></table></div>')
    return "\n".join(out)


def glossary_rows():
    return [list(g) for g in COMMON["glossary"]]


def render_html(spec):
    pid = spec["id"]
    toc = []
    body = []
    for n, ch in enumerate(COMMON["chapters"], 1):
        subs = "".join(f'<li><a href="#s{n}-{i}">{html.escape(s)}</a></li>' for i, s in enumerate(ch["sections"], 1))
        toc.append(f'<li><a href="#c{n}">{html.escape(ch["title"])}</a><ol>{subs}</ol></li>')
        body.append(f'<h2 id="c{n}">{n}. {html.escape(ch["title"])}</h2>')
        body.append(blocks_html(spec["chapters"][ch["id"]], n, [0, 0]))
    gn = len(COMMON["chapters"]) + 1
    toc.append(f'<li><a href="#c{gn}">부록: 공통 용어</a></li>')
    body.append(f'<h2 id="c{gn}">부록. 공통 용어</h2><p>모든 개발 문서가 같은 표준 용어(D-015 표준 용어표, D-011·D-012·D-014·D-017 결정)를 씁니다.</p>')
    body.append(blocks_html([{"table": {"head": ["표준 용어", "뜻", "쓰지 않는 말"], "rows": glossary_rows()}},
                             {"table": {"head": ["틀", "이름"], "rows": [list(x) for x in COMMON["screenTypes"]],
                                        "caption": "D-015 화면 유형별 틀 (UI 장에서 인용)"}}], gn, [0, 0]))
    meta = [("제품 ID", f"<code>{html.escape(pid)}</code>"), ("작성 기준 버전", html.escape(spec["version"])),
            ("구분", {"core": "코어", "addon": "애드온", "variant": "코어 변형·별도 제품"}[spec["kind"]]),
            ("소스 위치", f"<code>{html.escape(spec['source'])}</code>"), ("메인 파일", f"<code>{html.escape(spec['mainFile'])}</code>"),
            ("작성 기준일", html.escape(spec.get("updated", "")))]
    meta_html = "<table class='meta'>" + "".join(f"<tr><td>{k}</td><td>{v}</td></tr>" for k, v in meta) + "</table>"
    title = f"{spec['title']} {COMMON['docTitle']}"
    return f"""<!DOCTYPE html>
<html lang="ko"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="color-scheme" content="light dark"><title>{html.escape(title)}</title><style>{CSS}</style></head>
<body><div class="layout"><nav class="toc" aria-label="목차"><a class="back" href="../index.html">← 전체 목록</a>
<div><strong>{html.escape(spec['title'])}</strong></div><ol>{''.join(toc)}</ol>
<p><a href="{pid}-dev-spec.docx">Word 문서(docx) 받기</a></p></nav>
<main><h1>{html.escape(title)}</h1><p class="summary">{inline_html(spec['summary'])}</p>{meta_html}
{''.join(body)}
</main></div></body></html>
"""


# ---------- DOCX ----------
def render_docx(spec, path):
    from docx import Document
    from docx.enum.table import WD_TABLE_ALIGNMENT
    from docx.oxml import OxmlElement
    from docx.oxml.ns import qn
    from docx.shared import Pt, RGBColor, Cm

    doc = Document()
    sec = doc.sections[0]
    sec.page_width, sec.page_height = Cm(21), Cm(29.7)
    for side in ("left_margin", "right_margin"):
        setattr(sec, side, Cm(2))
    sec.top_margin = sec.bottom_margin = Cm(2)

    def set_font(style_or_run, name="맑은 고딕", size=None):
        f = style_or_run.font
        f.name = name
        rpr = style_or_run.element.get_or_add_rPr()
        fonts = rpr.find(qn("w:rFonts"))
        if fonts is None:
            fonts = OxmlElement("w:rFonts")
            rpr.append(fonts)
        for a in ("w:ascii", "w:hAnsi", "w:eastAsia", "w:cs"):
            fonts.set(qn(a), name)
        if size:
            f.size = Pt(size)

    set_font(doc.styles["Normal"], size=10)
    for lvl, sz in ((1, 16), (2, 13), (3, 11), (4, 10)):
        st = doc.styles[f"Heading {lvl}"]
        set_font(st, size=sz)
        st.font.color.rgb = RGBColor(0x1D, 0x1D, 0x1F)
    title_style = doc.styles["Title"]
    set_font(title_style, size=24)

    def add_inline(par, text, size=None):
        for part in INLINE.split(str(text)):
            if not part:
                continue
            if part.startswith("`") and part.endswith("`") and len(part) > 1:
                r = par.add_run(part[1:-1])
                set_font(r, "Consolas", 9)
            elif part.startswith("**") and part.endswith("**") and len(part) > 3:
                r = par.add_run(part[2:-2])
                r.bold = True
                if size:
                    r.font.size = Pt(size)
            else:
                r = par.add_run(part)
                if size:
                    r.font.size = Pt(size)

    def shade(cell, color):
        tcpr = cell._element.get_or_add_tcPr()
        s = OxmlElement("w:shd")
        s.set(qn("w:val"), "clear")
        s.set(qn("w:color"), "auto")
        s.set(qn("w:fill"), color)
        tcpr.append(s)

    def add_table(head, rows, caption=None, weights=None):
        if caption:
            p = doc.add_paragraph()
            p.paragraph_format.keep_with_next = True
            r = p.add_run(caption)
            r.italic = True
            r.font.size = Pt(9)
        tbl = doc.add_table(rows=1, cols=len(head))
        tbl.style = "Table Grid"
        tbl.alignment = WD_TABLE_ALIGNMENT.CENTER
        # Keep compact identifiers/HTTP verbs readable instead of allowing
        # Word's automatic layout to squeeze them to one character per line.
        first = str(head[0]).strip().lower()
        compact_first = first == "id" or first in {"메서드", "http 메서드", "http"}
        column_widths = None
        if weights:
            available = sec.page_width - sec.left_margin - sec.right_margin
            column_widths = [int(available * weight / sum(weights)) for weight in weights]
        elif compact_first and len(head) > 1:
            available = sec.page_width - sec.left_margin - sec.right_margin
            first_width = Cm(1.5 if first == "id" else 1.6)
            weights = []
            for label in head[1:]:
                label = str(label)
                if label in {"사용자", "대상", "역할", "구분"}:
                    weights.append(0.65)
                elif label in {"설명", "동작", "뜻", "하는 일"}:
                    weights.append(2.8)
                elif "근거" in label or "파일" in label:
                    weights.append(1.7)
                else:
                    weights.append(1.2)
            column_widths = [first_width] + [int((available - first_width) * weight / sum(weights)) for weight in weights]
        if column_widths:
            tbl.autofit = False
            for column, width in zip(tbl.columns, column_widths):
                column.width = width
        for i, h in enumerate(head):
            c = tbl.rows[0].cells[i]
            c.text = ""
            add_inline(c.paragraphs[0], h, 9)
            for r in c.paragraphs[0].runs:
                r.bold = True
            c.paragraphs[0].paragraph_format.keep_with_next = True
            shade(c, "EDEDF0")
        # 머리 행 반복
        trpr = tbl.rows[0]._tr.get_or_add_trPr()
        th = OxmlElement("w:tblHeader")
        th.set(qn("w:val"), "true")
        trpr.append(th)
        for row in rows:
            cells = tbl.add_row().cells
            # Keep one record together across pages; a repeated table header
            # alone cannot identify the trailing half of a split row.
            row_props = cells[0]._tc.getparent().get_or_add_trPr()
            row_props.append(OxmlElement("w:cantSplit"))
            for i, v in enumerate(row):
                cells[i].text = ""
                lines = str(v).split("\n")
                add_inline(cells[i].paragraphs[0], lines[0], 9)
                for ln in lines[1:]:
                    add_inline(cells[i].add_paragraph(), ln, 9)
        if column_widths:
            for row in tbl.rows:
                for cell, width in zip(row.cells, column_widths):
                    cell.width = width
        doc.add_paragraph()

    def add_blocks(blocks, cnum):
        c3 = c4 = 0
        for b in blocks:
            if "h3" in b:
                c3 += 1
                c4 = 0
                doc.add_heading(f"{cnum}.{c3} {b['h3']}", level=2)
            elif "h4" in b:
                c4 += 1
                doc.add_heading(f"{cnum}.{c3}.{c4} {b['h4']}", level=3)
            elif "p" in b:
                p = doc.add_paragraph()
                if b.get("keepWithNext"):
                    p.paragraph_format.keep_with_next = True
                add_inline(p, b["p"])
            elif "note" in b:
                p = doc.add_paragraph()
                r = p.add_run("참고: ")
                r.bold = True
                add_inline(p, b["note"])
                p.paragraph_format.left_indent = Cm(0.5)
            elif "ul" in b:
                for x in b["ul"]:
                    add_inline(doc.add_paragraph(style="List Bullet"), x)
            elif "ol" in b:
                for k, x in enumerate(b["ol"], 1):
                    p = doc.add_paragraph()
                    p.paragraph_format.left_indent = Cm(0.6)
                    p.paragraph_format.first_line_indent = Cm(-0.6)
                    p.add_run(f"{k}. ")
                    add_inline(p, x)
            elif "code" in b:
                lines = b["code"].rstrip("\n").split("\n")
                compact = len(lines) <= 12 and sum(len(line) for line in lines) <= 1800
                for index, ln in enumerate(lines):
                    p = doc.add_paragraph()
                    if compact:
                        p.paragraph_format.keep_together = True
                        p.paragraph_format.keep_with_next = index < len(lines) - 1
                    p.paragraph_format.space_after = Pt(0)
                    p.paragraph_format.left_indent = Cm(0.4)
                    r = p.add_run(ln if ln else " ")
                    set_font(r, "Consolas", 8.5)
                doc.add_paragraph()
            elif "table" in b:
                t = b["table"]
                add_table(t["head"], t.get("rows", []), t.get("caption"), t.get("columnWeights"))

    title = f"{spec['title']} {COMMON['docTitle']}"
    doc.core_properties.title = title
    doc.core_properties.subject = COMMON["collection"]
    doc.add_paragraph(title, style="Title")
    add_inline(doc.add_paragraph(), spec["summary"])
    kind = {"core": "코어", "addon": "애드온", "variant": "코어 변형·별도 제품"}[spec["kind"]]
    add_table(["항목", "값"], [["제품 ID", f"`{spec['id']}`"], ["작성 기준 버전", spec["version"]], ["구분", kind],
                                ["소스 위치", f"`{spec['source']}`"], ["메인 파일", f"`{spec['mainFile']}`"],
                                ["작성 기준일", spec.get("updated", "")]])
    doc.add_heading("목차", level=1)
    for n, ch in enumerate(COMMON["chapters"], 1):
        p = doc.add_paragraph()
        p.paragraph_format.space_after = Pt(0)
        p.paragraph_format.keep_with_next = True
        p.add_run(f"{n}. {ch['title']}").bold = True
        p2 = doc.add_paragraph(", ".join(f"{n}.{i} {s}" for i, s in enumerate(ch["sections"], 1)))
        p2.paragraph_format.left_indent = Cm(0.6)
        p2.runs[0].font.size = Pt(9)
    doc.add_paragraph("부록. 공통 용어")
    for n, ch in enumerate(COMMON["chapters"], 1):
        if n == 1:
            doc.add_page_break()
        doc.add_heading(f"{n}. {ch['title']}", level=1)
        add_blocks(spec["chapters"][ch["id"]], n)
    doc.add_heading("부록. 공통 용어", level=1)
    doc.add_paragraph("모든 개발 문서가 같은 표준 용어(D-015 표준 용어표, D-011·D-012·D-014·D-017 결정)를 씁니다.")
    add_table(["표준 용어", "뜻", "쓰지 않는 말"], glossary_rows())
    add_table(["틀", "이름"], [list(x) for x in COMMON["screenTypes"]], "D-015 화면 유형별 틀 (UI 장에서 인용)")
    if spec.get("wordLayout", {}).get("compactEnd"):
        # Word requires a final paragraph after a table; keep that spacer
        # from spilling onto a page that otherwise contains only a footer.
        end = doc.paragraphs[-1]
        if not end.text:
            end.paragraph_format.space_before = Pt(0)
            end.paragraph_format.space_after = Pt(0)
            end.paragraph_format.line_spacing = Pt(1)
            end.paragraph_format.keep_with_next = False
            end.add_run().font.size = Pt(1)
    # 쪽 번호 바닥글
    fp = sec.footer.paragraphs[0]
    fp.text = f"{title} · "
    r = fp.add_run()
    for t, v in (("begin", None), (None, "PAGE"), ("end", None)):
        if t:
            e = OxmlElement("w:fldChar")
            e.set(qn("w:fldCharType"), t)
        else:
            e = OxmlElement("w:instrText")
            e.set(qn("xml:space"), "preserve")
            e.text = v
        r._r.append(e)
    doc.save(path)


def stats(spec):
    chars = tables = 0
    for blocks in spec["chapters"].values():
        for b in blocks:
            for k in BLOCK_KEYS & set(b):
                v = b[k]
                if k == "table":
                    tables += 1
                    chars += sum(len(str(c)) for r in v.get("rows", []) for c in r)
                elif isinstance(v, list):
                    chars += sum(len(str(x)) for x in v)
                else:
                    chars += len(str(v))
    return chars, tables


def build(pid, html_only=False):
    spec = load_spec(pid)
    errs = validate(spec, pid)
    if errs:
        print(f"[{pid}] 검사 실패 {len(errs)}건:")
        for e in errs:
            print("  -", e)
        return False
    write_text(os.path.join(ROOT, pid, f"{pid}-dev-spec.html"), render_html(spec))
    if not html_only:
        render_docx(spec, os.path.join(ROOT, pid, f"{pid}-dev-spec.docx"))
    c, t = stats(spec)
    print(f"[{pid}] {'HTML ' if html_only else ''}생성 완료: 본문 {c:,}자, 표 {t}개")
    return True


def product_ids():
    reg = json.load(open(os.path.join(REPO, "_release-kit", "plugins.json"), encoding="utf-8"))
    return [p["id"] for p in sorted(reg["plugins"], key=lambda p: (p["order"], p["id"]))]


def header_version(pid):
    reg = json.load(open(os.path.join(REPO, "_release-kit", "plugins.json"), encoding="utf-8"))
    p = next(x for x in reg["plugins"] if x["id"] == pid)
    text = open(os.path.join(REPO, p["source"], p["mainFile"]), encoding="utf-8", errors="replace").read(4000)
    m = re.search(r"Version:\s*([^\s*]+)", text)
    return m.group(1) if m else ""


def header_note(pid, ver):
    cur = header_version(pid)
    if not cur or cur == ver:
        return ""
    return f"<br><small>(현재 {html.escape(cur)}: 문서 이후 변경분 미반영)</small>"


def render_index():
    rows = []
    kinds = {"core": "코어", "addon": "애드온", "variant": "코어 변형·별도 제품"}
    for pid in product_ids():
        sp = os.path.join(ROOT, pid, "spec.json")
        if not os.path.exists(sp):
            rows.append(f"<tr><td><code>{pid}</code></td><td colspan='6'>문서 없음</td></tr>")
            continue
        spec = load_spec(pid)
        c, t = stats(spec)
        h = os.path.join(ROOT, pid, f"{pid}-dev-spec.html")
        d = os.path.join(ROOT, pid, f"{pid}-dev-spec.docx")
        dk = f"{os.path.getsize(d) // 1024:,} KB" if os.path.exists(d) else "-"
        rows.append(
            f"<tr><td><strong>{html.escape(spec['title'])}</strong><br><code>{pid}</code></td>"
            f"<td>{html.escape(spec['version'])}{header_note(pid, spec['version'])}</td><td>{kinds[spec['kind']]}</td>"
            f"<td>{inline_html(spec['summary'])}</td><td>{c:,}자 · 표 {t}개</td>"
            f"<td><a href='{pid}/{pid}-dev-spec.html'>HTML</a> · <a href='{pid}/{pid}-dev-spec.docx'>Word</a> ({dk})</td></tr>")
    chap = "".join(f"<li>{html.escape(c['title'])}: {html.escape(' · '.join(c['sections']))}</li>" for c in COMMON["chapters"])
    page = f"""<!DOCTYPE html>
<html lang="ko"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="color-scheme" content="light dark"><title>{COMMON['collection']}</title><style>{CSS}
main{{max-width:1300px;margin:0 auto}}.tw .index-table{{table-layout:fixed;min-width:1080px}}</style></head><body><main>
<h1>{COMMON['collection']}</h1>
<p class="summary"><code>_release-kit/plugins.json</code>에 등록된 제품별 개발 문서입니다. 문서마다 HTML과 Word(docx) 두 형식이 있고 내용은 같습니다. 코드 없이도 다시 개발할 수 있도록 실제 코드를 근거로 작성했습니다.</p>
<div class="tw"><table class="index-table"><colgroup><col style="width:18%"><col style="width:10%"><col style="width:8%"><col style="width:43%"><col style="width:10%"><col style="width:11%"></colgroup><thead><tr><th>제품</th><th>작성 기준 버전<br>(현재 헤더)</th><th>구분</th><th>요약</th><th>분량</th><th>문서</th></tr></thead><tbody>
{''.join(rows)}</tbody></table></div>
<h2>공통 목차</h2><p>모든 문서가 아래 10개 장과 절을 같은 순서로 씁니다. 해당 내용이 없는 절은 "해당 없음"과 이유를 적었습니다.</p><ol>{chap}<li>부록: 공통 용어</li></ol>
<h2>다시 만들기</h2><p>원본은 각 폴더의 <code>spec.json</code>입니다. 수정 후 <code>python docs/dev-specs/_build/build.py all</code>로 HTML·Word·색인을 다시 만듭니다.</p>
</main></body></html>
"""
    write_text(os.path.join(ROOT, "index.html"), page)


def main():
    if len(sys.argv) < 2:
        print(__doc__)
        return 1
    cmd = sys.argv[1]
    if cmd == "validate":
        spec = load_spec(sys.argv[2])
        errs = validate(spec, sys.argv[2])
        for e in errs:
            print("  -", e)
        print("검사 통과" if not errs else f"검사 실패 {len(errs)}건")
        return 1 if errs else 0
    if cmd == "build":
        return 0 if build(sys.argv[2]) else 1
    if cmd == "html":
        ids = [sys.argv[2]] if len(sys.argv) > 2 else product_ids()
        ok = True
        for pid in ids:
            ok = build(pid, html_only=True) and ok
        return 0 if ok else 1
    if cmd == "index":
        render_index()
        return 0
    if cmd == "all":
        ok = True
        for pid in product_ids():
            if os.path.exists(os.path.join(ROOT, pid, "spec.json")):
                ok = build(pid) and ok
            else:
                print(f"[{pid}] spec.json 없음")
                ok = False
        render_index()
        return 0 if ok else 1
    print(__doc__)
    return 1


if __name__ == "__main__":
    sys.stdout.reconfigure(encoding="utf-8")
    sys.exit(main())
