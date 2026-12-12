# llm-gateway-php

<p>
  <img alt="PHP" src="https://img.shields.io/badge/PHP-8.1+-00D4FF?style=flat-square&logo=php&logoColor=white" />
  <img alt="OpenAI Compatible" src="https://img.shields.io/badge/API-OpenAI%20Compatible-2DD4BF?style=flat-square" />
  <img alt="SQLite" src="https://img.shields.io/badge/Storage-SQLite-FFFFFF?style=flat-square" />
  <img alt="License" src="https://img.shields.io/badge/License-MIT-0D0D12?style=flat-square" />
</p>

> 🇺🇸 **Lightweight Self-Hosted OpenAI-Compatible AI Proxy, Response Cache & Token Cost Ledger** in pure PHP 8 + SQLite (zero frameworks, zero Docker) — drop in front of OpenAI, OpenRouter, Gemini, or local Ollama to cut API bills and enforce per-client budgets.  
> 🇧🇷 **AI Gateway / Proxy compatível com OpenAI em PHP 8 puro + SQLite** — cache automático de respostas (`0ms` / `\$0`), controle de orçamento por cliente, ledger de tokens/custo e painel Dark Noir (sem Docker nem frameworks pesados).

## Features
- **Drop-in `/v1/chat/completions` proxy** (`X-Cache: HIT|MISS`, `X-Gateway-Cost-USD`).
- **Response Caching in SQLite:** Identical prompts return instantly at `\$0` cost.
- **Per-Client Budget Guard:** Automatically blocks runaway loops before blowing your monthly API bill.
- **Zero-Bloat Noir Dashboard:** Live hit rate, total spent, and savings at `http://localhost:8080`.

## Quick Start

```bash
export LLM_UPSTREAM_URL="https://api.openai.com/v1/chat/completions"
export LLM_API_KEY="sk-your-key"
export LLM_MAX_BUDGET_USD="10.00"

php -S localhost:8080 -t public
```

## Tests
```bash
php tests/GatewayTest.php
```

## License
MIT — Copyright (c) 2026 Caddinsk.
