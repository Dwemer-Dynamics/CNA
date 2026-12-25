<p align="center">
  <img src="assets/icon.png" alt="Campaign for North Africa (1940–43)" width="96" height="96">
</p>

<h1 align="center">THE CAMPAIGN FOR NORTH AFRICA (1940–43)</h1>

<p align="center"><b>1:1 1979 SPI Desert War Simulation &amp; Multi-Agent AI Command Staff for DwemerDistro.</b></p>

<p align="center">
  <a href="https://github.com/Dwemer-Dynamics/CNA/releases"><img src="https://img.shields.io/badge/Version-v1.0.0-d98f40?style=for-the-badge" alt="Version v1.0.0"></a>
  <a href="https://github.com/Dwemer-Dynamics/DwemerDistro-Installer/releases/latest"><img src="https://img.shields.io/badge/DwemerDistro-Custom%20Mod-d98f40?style=for-the-badge" alt="DwemerDistro Custom Mod"></a>
  <a href="https://discord.gg/NDn9qud2ug"><img src="https://img.shields.io/badge/Discord-Join-5865F2?style=for-the-badge&logo=discord&logoColor=white" alt="Discord"></a>
  <a href="https://www.patreon.com/DwemerDynamics"><img src="https://img.shields.io/badge/Patreon-Support-F96854?style=for-the-badge&logo=patreon&logoColor=white" alt="Patreon"></a>
</p>

<p align="center">
  <img src="assets/readme/warroom-overview.png" alt="CNA 1979 SPI Operations Room — Map, War-Room Ink Overlays, Turn Track, Turning-Point Pins and Staff Credibility" width="900">
</p>

## What is CNA?

CNA is a DwemerDistro custom mod that implements a 1:1 digital simulation of SPI’s 1979 *The Campaign for North Africa: The Desert War 1940–43* — complete with all 9 historical scenarios, 78 data tables, 18-phase Sequence of Play, and two 5-officer AI Command Staffs who debate, learn, and wage the entire 111-turn war under strict Fog of War.

- **Watch or take command.** Run full wars in **Spectator** mode, jump into **Takeover** to play as Commander-in-Chief and issue plain-English operational orders to your staff, or take full manual control in **Player** mode under strict Fog of War.
- **Ten real commanders.** Tune all 5 Axis and 5 Commonwealth officers (*C-in-C, Logistics, Frontline, Air, Rear Area*) with 8 WWII personality archetypes, aggression/caution/friction sliders, standing orders, per-side LLM models, or one-click **Randomize**.
- **They debate and learn.** Each Game-Turn runs a 3-round parallel War Council (Briefs → Cross-Staff Rebuttals → C-in-C Synthesis) backed by searchable PostgreSQL AAR memory, **Staff Credibility** scoring, and a decaying **Sector Threat Heatmap**.
- **Fast stage decisions.** OpenRouter’s `typesafe/jev-1.13` Decision Model evaluates tactical OpStage forks (`initiative_order`, `operational_axis`, `air_focus`, `logistics_focus`) in ~165 ms while the local 1979 rules engine enforces 100% rules legality (`0` illegal commands).
- **Authentic 1979 SPI chrome.** Includes §52.6 Italian Pasta Water, §49.3 fuel evaporation, Malta convoy raids, Rommel HQ mechanics, coastal shipping, harbour clearing, defensive minefields, well warfare, and 33-class strategic production.
- **Replay, fork, and print the War Diary.** Scrub turning-point pins on the Replay Bar, fork alternate timelines from any checkpoint, compare LLM models in **AI Telemetry**, and export or print the **1979 AAR War Diary Booklet**.

## Screenshots

<table>
  <tr>
    <td width="50%">
      <img src="assets/readme/commanders-settings.png" alt="10-Commander Personalities, Sliders, Archetypes and Per-Side Model Tuning">
      <p align="center"><sub><b>10-Commander Fine-Tuning &amp; Randomizer</b> — archetypes, sliders, standing orders &amp; per-side models</sub></p>
    </td>
    <td width="50%">
      <img src="assets/readme/aar-war-diary.png" alt="Printable 1979 SPI After-Action Report and War Diary Booklet">
      <p align="center"><sub><b>1979 SPI AAR War Diary Booklet</b> — VP timeline curve, §52.6 logistics ledger, turning points &amp; credibility</sub></p>
    </td>
  </tr>
</table>

## Get started

You need Windows with [DwemerDistro](https://github.com/Dwemer-Dynamics/DwemerDistro-Installer/releases/latest) (PHP 8.4 + PostgreSQL 17). No Node.js toolchain is needed in WSL — the built 1979 Operations Room UI is bundled in [`ui/dist/`](ui/dist/).

1. **Install [DwemerDistro](https://github.com/Dwemer-Dynamics/DwemerDistro-Installer/releases/latest), then click Update Distro.** Follow the [DwemerDistro installation guide](https://dwemerdynamics.com/custom-mods/installation/#InstallDistro).
2. **Install CNA from the DwemerDistro Launcher (1-click):**
   - Open **Mods → Custom mods → Browse community mods**
   - Select **Campaign for North Africa (1940-43)** and click **Install** (no external game install needed — CNA is a standalone browser app)
   - Or install from WSL CLI:

   ```bash
   sudo ddistro_custom_mod release-check https://github.com/Dwemer-Dynamics/CNA --json
   # Copy commit + release_hash from release-check:
   sudo ddistro_custom_mod release-install https://github.com/Dwemer-Dynamics/CNA --tag v1.0.1 --expect-commit <COMMIT> --expect-release <RELEASE_SHA256>
   ```

3. **Open the Operations Room:** Go to [http://127.0.0.1:19000/CnaServer/ui/](http://127.0.0.1:19000/CnaServer/ui/) (port `19000` is DwemerDistro’s default `CUSTOM_MODS_PORT`; CNA uses relative URLs and follows any `19000–19999` port set in `/etc/dwemerdistro_services.conf`). Verify service health at [http://127.0.0.1:19000/CnaServer/health.php](http://127.0.0.1:19000/CnaServer/health.php).
4. **Choose your AI preset in Settings:** Fresh installs default to offline **Offline Mock** ($0, no API calls). Open **Settings → Quick Presets** to switch in one click:

| Preset | 4 Specialists | C-in-C Synthesis | Stage Decisions | Notes |
| --- | --- | --- | --- | --- |
| **Brisk OpenRouter** *(Recommended)* | `deepseek/deepseek-v4.1-flash` | `anthropic/claude-haiku-5.5` | `typesafe/jev-1.13` | Fast, sharp WWII prose, ~$0.002/turn |
| **Ultra-Budget** | `qwen/qwen3.7-flash` | `deepseek/deepseek-v4.1-flash` | `typesafe/jev-1.13` | Lowest-cost live OpenRouter stack |
| **Deep Strategist** | `deepseek/deepseek-v4.1-flash` | `deepseek/deepseek-v3.2` | `typesafe/jev-1.13` | Deeper strategic C-in-C synthesis |
| **Offline Mock** | Built-in staff | Built-in staff | Scored baseline | $0 offline local play |

> [!TIP]
> **Automatic DwemerDistro Key Inheritance:** Leave the OpenRouter / JEV API key blank in Settings and CNA automatically inherits your global `OpenRouter` key from DwemerDistro’s `dwemer.core_api_badge` table.

### Updating CNA

Open **Mods → Custom mods → Campaign for North Africa (1940-43)** in the DwemerDistro Launcher and click **Update**, or run `ddistro_custom_mod release-check` / `release-update cna` in WSL.

## Help

- [DwemerDistro Custom Mods Docs](https://dwemerdynamics.com/custom-mods/): installation, configuration, and port management
- [Architecture & API Contracts](docs/ARCHITECTURE.md): engine layers, endpoints, and database schema
- [Third-Party Notices & Licenses](THIRD_PARTY_NOTICES.md): upstream rules/data attribution
- Still stuck? Ask in [Discord](https://discord.gg/NDn9qud2ug).

<details>
<summary><b>For developers</b></summary>

### Stack & Architecture

Pure **PHP 8.4** (no Composer/frameworks) + **PostgreSQL 17** (`pg_trgm`, `GENERATED tsvector` GIN indexes, `LISTEN/NOTIFY` worker wakeups) + **Preact / TypeScript / Canvas2D** UI loaded via [`ui/index.php`](ui/index.php) and `ui/dist/.vite/manifest.json`.

1. **War Council ([`lib/AI/CommandStaff.php`](lib/AI/CommandStaff.php), [`lib/AI/LlmClient.php`](lib/AI/LlmClient.php)):** Parallel `curl_multi` Round 1 specialist briefs → Round 2 friction-driven rebuttals → Round 3 C-in-C synthesis with SQL 3-turn event digests, side-isolated AAR memory (`pg_trgm` dedup), Staff Credibility scores, and Sector Threat heatmaps.
2. **Stage Decision Models ([`lib/AI/DecisionClient.php`](lib/AI/DecisionClient.php), [`lib/AI/TacticalDecisionMaker.php`](lib/AI/TacticalDecisionMaker.php)):** Supports `mock`, OpenRouter `jev` (`typesafe/jev-1.13`), or fast OpenAI-compatible `llm` with strict timeout, confidence threshold, and deterministic baseline fallback.
3. **Authoritative Rules Engine ([`lib/Engine/`](lib/Engine/), [`lib/AI/OperationalPlanner.php`](lib/AI/OperationalPlanner.php)):** Compiles directives and commander sliders into 100% legal 1979 SPI commands across multi-turn operational phases (`stockpile → breakthrough → exploit → consolidate_port`).

PostgreSQL migrations run automatically via [`scripts/migrate.php`](scripts/migrate.php):
- [`sql/001_initial_schema.sql`](sql/001_initial_schema.sql) — campaigns, events, checkpoints, staff messages & directives
- [`sql/002_ai_council_and_memory.sql`](sql/002_ai_council_and_memory.sql) — War Council sessions, stage decisions, and `tsvector` AAR memory
- [`sql/003_commander_learning_and_rosters.sql`](sql/003_commander_learning_and_rosters.sql) — per-campaign rosters, live council progress, staff credibility & sector threats

### Verify & Rebuild

Run the 11-suite PHP verification suite (2,197 assertions) and Python data/map/coverage checks from the repo root in WSL:

```bash
php tests/run.php
python3 tools/check_data.py data
python3 tools/map_build.py --check
python3 tools/check_coverage.py --sections 1-65
```

Rebuild the 1979 Operations Room UI (Node.js required only on dev machines; commit the generated `ui/dist/`):

```bash
npm ci --prefix ui-src
cd ui-src && npm run build
```

</details>
