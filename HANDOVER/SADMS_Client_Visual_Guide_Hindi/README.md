# SADMS Client Visual Guide (Hindi)

This folder holds the client-facing Hindi guide to SADMS, titled "SADMS — Application Flow & Module Guide". It was prepared by Turning Point Infotech Pvt. Ltd., and the facts in it were checked on 2026-10-05.

| Path | What it is |
|---|---|
| `output/SADMS_Client_Visual_Guide_Hindi.pdf` | The final PDF. It is A4 with landscape pages for the swimlanes and wide maps. The Hindi font is embedded, the text is selectable and the diagrams are vector. |
| `src/sections/*.html` | Editable content, one file per section. `07_scenarios.html` is generated; edit `src/gen_scenarios.py` instead. |
| `src/style.css` | Layout and colours. |
| `src/build.js` | The build script. |
| `src/swimlane.js` | The swimlane generator. |
| `src/gen_scenarios.py` | Generates section 7 from the harness output. |
| `src/fonts/` | Noto Sans Devanagari Regular, Medium and Bold (SIL Open Font License; see `OFL.txt`). |
| `diagrams/*.mmd` | Editable Mermaid sources, numbered in document order. |
| `diagrams/18_swimlane_part*.json` | Editable swimlane data. |
| `diagrams/svg/*.svg` | The rendered vector SVG of every diagram, as used in the PDF. They use the `DocHindi` font name, so view them in a browser with Noto Sans Devanagari available. |
| `evidence/EVIDENCE_AND_LIMITATIONS.md` | The evidence baseline, the verification gaps and the known limitations. |
| `evidence/guide_scenarios_harness.php`, `evidence/guide_scenarios_router.php`, `evidence/scenarios.jsonl` | The isolated test harness, its router and its raw output. It uses fictional data only. |

## Rebuild

Run these from this folder. The build needs Node, Playwright (Chromium), Mermaid 11 and poppler (`pdftotext`):

```bash
python3 src/gen_scenarios.py                      # only if evidence/scenarios.jsonl changed
PW_PATH=/path/to/node_modules/playwright \
MERMAID_JS=/path/to/node_modules/mermaid/dist/mermaid.min.js \
node src/build.js
```

The build:

1. renders every diagram with the embedded Hindi font;
2. saves the SVGs;
3. reports diagram labels smaller than 8 pt, horizontal overflow, raw Mermaid text and broken internal links;
4. prints the PDF twice so that the table of contents gets real page numbers.

The page footer is in Latin script and uses Arial, because Chrome's footer templates cannot load web fonts.
