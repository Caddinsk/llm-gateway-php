<p align="center">
  <img src="assets/banner.svg" width="100%" alt="llm-gateway-php Banner" />
</p>

<p align="center">
  <img alt="CI" src="https://img.shields.io/github/actions/workflow/status/Caddinsk/llm-gateway-php/ci.yml?style=for-the-badge&label=PHP%20CI&labelColor=0D0D12" />
  <img alt="PHP" src="https://img.shields.io/badge/PHP-8.1+-00D4FF?style=for-the-badge&labelColor=0D0D12" />
  <img alt="SQLite" src="https://img.shields.io/badge/Storage-SQLite-2DD4BF?style=for-the-badge&labelColor=0D0D12" />
  <img alt="License" src="https://img.shields.io/badge/License-MIT-FFFFFF?style=for-the-badge&labelColor=0D0D12" />
</p>

> 🇺🇸 **Lightweight Self-Hosted OpenAI-Compatible AI Proxy, Response Cache & Token Cost Ledger** in pure PHP 8 + SQLite (zero frameworks, zero Docker) — cut API bills and enforce per-client spending limits.  
> 🇧🇷 **AI Gateway compatível com OpenAI em PHP 8 puro + SQLite** — cache automático de respostas (`0ms` / `\$0`), controle de orçamento por cliente, ledger de tokens e painel Dark Noir.

### Architecture

```mermaid
flowchart LR
  App["App / OpenAI SDK"] --> Proxy["POST /v1/chat/completions"]
  Proxy --> Cache{"SQLite Cache Hit?"}
  Cache -->|HIT| Fast["Return Instant Response ($0)"]
  Cache -->|MISS| Budget{"Under Budget?"}
  Budget -->|Yes| Upstream["OpenAI / Gemini / OpenRouter / Ollama"]
  Upstream --> Ledger["Cache + Cost Ledger + Noir Dashboard"]
```

### Quick Start

```bash
export LLM_UPSTREAM_URL="https://api.openai.com/v1/chat/completions"
export LLM_API_KEY="sk-your-key"
export LLM_MAX_BUDGET_USD="10.00"

php -S localhost:8080 -t public
```

### Tests
```bash
php tests/GatewayTest.php
```

---
MIT License — Copyright (c) 2026 Caddinsk.
