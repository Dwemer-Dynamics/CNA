# Third-Party Notices and Data Provenance

This repository incorporates open-source reference datasets, restated rules, rulings, and validation tools from the **CNA Living Rules** project (`basmith7/cna`) so that the simulation engine operates on complete, schema-validated, errata-corrected 1979 *The Campaign for North Africa* game parameters.

## CNA Living Rules (`basmith7/cna`)

- **Upstream repository:** <https://github.com/basmith7/cna>
- **Imported commit:** `c8769224721feb252cef530a2099cb44efbd6f28`
- **Licensing by directory (per upstream `LICENSE`):**
  - `data/` (78 tables, 91 JSON Schemas, 5+1 map sheets with 7,073 hexes and 4,365 hexsides, 3 nation OA rosters with 1,024 unit entries, 9 scenarios, 7 errata overlay patches, and SPI case index): **CC0 1.0 Universal** ([LICENSES/CC0-1.0.txt](LICENSES/CC0-1.0.txt))
  - `rules/` (37 restated rule files covering §§1–65 across Land, Air, Logistics, and Scenarios) and `rulings/` (175 ambiguity rulings): **CC-BY-SA 4.0 International** ([LICENSES/CC-BY-SA-4.0.txt](LICENSES/CC-BY-SA-4.0.txt))
  - `tools/` (`check_data.py`, `map_build.py`, `map_geom.py`, `map_seams.py`, `check_coverage.py`): **MIT License** ([LICENSES/MIT.txt](LICENSES/MIT.txt))

## NJHarman — Campaign for North Africa House Rules & Interpretations

- **Source:** <https://friendorfoe.com/war/cfna/houserules/>
- **Author:** NJHarman
- **License:** CC-BY-SA 4.0 International ([LICENSES/CC-BY-SA-4.0.txt](LICENSES/CC-BY-SA-4.0.txt))
- **Usage:** Quoted in individual ruling files under `rulings/` as documented in [LICENSES/UPSTREAM_ATTRIBUTION.md](LICENSES/UPSTREAM_ATTRIBUTION.md).

## Frontend Libraries & Bundled Fonts (`ui-src/` / `ui/dist/`)

- **Preact** (<https://preactjs.com/>) — MIT License. Bundled in the Operations Room browser UI (`ui/dist/`).
- **Barlow** & **Barlow Condensed** (via `@fontsource/barlow` and `@fontsource/barlow-condensed`, Jeremy Tribby) — SIL Open Font License 1.1 (OFL-1.1).
- **IBM Plex Mono** (via `@fontsource/ibm-plex-mono`, IBM Corp.) — SIL Open Font License 1.1 (OFL-1.1).
- **Courier Prime** (via `@fontsource/courier-prime`, Quote-Unquote Apps) — SIL Open Font License 1.1 (OFL-1.1).

## Non-Affiliation Notice

*The Campaign for North Africa: The Desert War 1940–43* is a 1979 wargame originally published by Simulations Publications, Inc. (SPI). This project is an independent, unofficial software implementation. No SPI rulebook text, map scans, or counter artwork is bundled in this repository; `data/` contains structured game parameters and facts under CC0-1.0, and `rules/` contains independently restated mechanics under CC-BY-SA-4.0.
