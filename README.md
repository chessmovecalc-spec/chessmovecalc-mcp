# ChessMoveCalc MCP Server

Free, remote [Model Context Protocol](https://modelcontextprotocol.io/) server with chess calculators for AI assistants such as Claude, ChatGPT, Cursor and VS Code.

- **Endpoint:** `https://chessmovecalc.com/api/mcp`
- **Transport:** Streamable HTTP (stateless)
- **Auth:** none. No API key, no account.
- **Website / docs:** https://chessmovecalc.com/mcp/

It is read-only, stores nothing and makes no outside calls.

## Tools

| Tool | What it does |
|---|---|
| `elo_rating_change` | Rating change for one or more games: expected score per game, points won or lost, new rating. K-factor is configurable and FIDE's 400-point rule is applied by default. |
| `elo_win_probability` | Expected score for two players from their Elo ratings. |
| `performance_rating` | Tournament performance rating from opponents' ratings and your score, with both the Elo-curve and linear estimates. |
| `validate_fen` | Validates a FEN: board shape, kings, pawns on back ranks, castling rights, en passant square, side not to move in check. Returns a diagram, material count and piece list. |
| `explain_chess_move` | Explains a SAN move such as `Nxe5+`, `O-O-O`, `exd6`, `e8=Q#` or `Rad1!?` in plain English. |

## Connect

**Claude (claude.ai / Desktop):** Settings → Connectors → Add custom connector → paste `https://chessmovecalc.com/api/mcp`.

**Claude Code**

```bash
claude mcp add --transport http chessmovecalc https://chessmovecalc.com/api/mcp
```

**Cursor / Windsurf / VS Code**

```json
{
  "mcpServers": {
    "chessmovecalc": { "url": "https://chessmovecalc.com/api/mcp" }
  }
}
```

**stdio-only clients** (via [mcp-remote](https://www.npmjs.com/package/mcp-remote))

```json
{
  "mcpServers": {
    "chessmovecalc": { "command": "npx", "args": ["-y", "mcp-remote", "https://chessmovecalc.com/api/mcp"] }
  }
}
```

## Example prompts

- "I'm 1480. I beat a 1620 and lost to a 1710 with K=20. New rating?"
- "Performance rating for 3.5/5 against 1650, 1720, 1580, 1800, 1690?"
- "Is this FEN legal? r1bqkb1r/pppp1ppp/2n2n2/4p2Q/2B1P3/8/PPPP1PPP/RNB1K1NR w KQkq - 4 4"
- "What does Nbd7 mean?"

## Self-hosting

The whole server is one dependency-free PHP 8.1+ file: [`mcp.php`](mcp.php). Put it behind any web server and route `POST /api/mcp` to it.

```bash
php -S 127.0.0.1:8000 mcp.php
curl -s -X POST http://127.0.0.1:8000 -H 'Content-Type: application/json' \
  -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'
```

## Fair play

These tools are for study, coaching, tournament admin and learning, not for help during a game you are playing.

## License

MIT. Made by [ChessMoveCalc](https://chessmovecalc.com/), free chess tools and guides.
