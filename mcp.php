<?php
/**
 * ChessMoveCalc MCP server (Model Context Protocol, Streamable HTTP transport, stateless).
 *
 * Public endpoint: https://chessmovecalc.com/api/mcp   (rewritten here by .htaccess)
 * Read-only, deterministic chess tools. No storage, no cookies, no third-party calls.
 */

declare(strict_types=1);

const CMC_SERVER_NAME    = 'com.chessmovecalc/chessmovecalc';
const CMC_SERVER_TITLE   = 'ChessMoveCalc';
const CMC_SERVER_VERSION = '1.0.0';
const CMC_SITE           = 'https://chessmovecalc.com';
const CMC_PROTOCOLS      = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];

// ---------------------------------------------------------------------------
// HTTP layer
// ---------------------------------------------------------------------------
if (PHP_SAPI !== 'cli' || getenv('CMC_MCP_HTTP')) {
    cmc_http_main();
}

function cmc_http_main(): void
{
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: POST, GET, OPTIONS, DELETE');
    header('Access-Control-Allow-Headers: Content-Type, Accept, Authorization, Mcp-Session-Id, Mcp-Protocol-Version, Last-Event-ID');
    header('Access-Control-Expose-Headers: Mcp-Session-Id, Mcp-Protocol-Version');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method === 'OPTIONS') {
        http_response_code(204);
        return;
    }
    if ($method === 'GET') {
        $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
        if (stripos($accept, 'text/event-stream') !== false) {
            // Stateless server: no server-initiated SSE stream.
            http_response_code(405);
            header('Allow: POST, OPTIONS');
            return;
        }
        // Friendly info document for humans / directory crawlers.
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'name'        => CMC_SERVER_NAME,
            'title'       => CMC_SERVER_TITLE,
            'version'     => CMC_SERVER_VERSION,
            'description' => 'Free chess MCP server: Elo rating change, win probability, performance rating, FEN validation and algebraic notation explainer.',
            'transport'   => 'streamable-http',
            'endpoint'    => CMC_SITE . '/api/mcp',
            'docs'        => CMC_SITE . '/mcp/',
            'tools'       => array_map(fn($t) => $t['name'], cmc_tool_defs()),
        ], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        return;
    }
    if ($method === 'DELETE') {
        http_response_code(405);
        return;
    }
    if ($method !== 'POST') {
        http_response_code(405);
        header('Allow: POST, GET, OPTIONS');
        return;
    }

    $raw = file_get_contents('php://input', false, null, 0, 262144);
    $msg = json_decode((string)$raw, true);
    header('Content-Type: application/json; charset=utf-8');
    if (!is_array($msg)) {
        http_response_code(400);
        echo json_encode(cmc_rpc_error(null, -32700, 'Parse error'));
        return;
    }

    $isBatch = array_is_list($msg) && $msg !== [];
    $items = $isBatch ? $msg : [$msg];
    $out = [];
    foreach ($items as $m) {
        $r = cmc_handle(is_array($m) ? $m : []);
        if ($r !== null) {
            $out[] = $r;
        }
    }
    if ($out === []) {
        http_response_code(202); // notifications / responses only
        return;
    }
    echo json_encode($isBatch ? $out : $out[0], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

// ---------------------------------------------------------------------------
// JSON-RPC dispatch
// ---------------------------------------------------------------------------
function cmc_rpc_error($id, int $code, string $message): array
{
    return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
}

function cmc_handle(array $m): ?array
{
    $id = $m['id'] ?? null;
    $method = $m['method'] ?? null;
    $isNotification = !array_key_exists('id', $m);

    if (!is_string($method)) {
        // A client response (result/error) or garbage: nothing to answer.
        return (isset($m['result']) || isset($m['error'])) ? null : cmc_rpc_error($id, -32600, 'Invalid Request');
    }
    if ($isNotification) {
        return null;
    }
    $params = is_array($m['params'] ?? null) ? $m['params'] : [];

    switch ($method) {
        case 'initialize':
            $asked = $params['protocolVersion'] ?? '';
            $ver = in_array($asked, CMC_PROTOCOLS, true) ? $asked : CMC_PROTOCOLS[0];
            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => [
                'protocolVersion' => $ver,
                'capabilities'    => ['tools' => ['listChanged' => false]],
                'serverInfo'      => [
                    'name'       => 'chessmovecalc',
                    'title'      => CMC_SERVER_TITLE,
                    'version'    => CMC_SERVER_VERSION,
                    'websiteUrl' => CMC_SITE,
                ],
                'instructions' => 'Deterministic chess utilities from ChessMoveCalc (chessmovecalc.com). '
                    . 'Use elo_rating_change for rating gains/losses, elo_win_probability for expected scores, '
                    . 'performance_rating for tournaments, validate_fen to check or describe a FEN position, '
                    . 'and explain_chess_move to translate a SAN move such as Nxe5+ into plain English.',
            ]];
        case 'ping':
            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => new stdClass()];
        case 'tools/list':
            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['tools' => cmc_tool_defs()]];
        case 'tools/call':
            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => cmc_call_tool(
                (string)($params['name'] ?? ''),
                is_array($params['arguments'] ?? null) ? $params['arguments'] : []
            )];
        case 'resources/list':
            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['resources' => []]];
        case 'prompts/list':
            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['prompts' => []]];
        default:
            return cmc_rpc_error($id, -32601, 'Method not found: ' . $method);
    }
}

// ---------------------------------------------------------------------------
// Tool definitions
// ---------------------------------------------------------------------------
function cmc_tool_defs(): array
{
    $ro = ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false];
    return [
        [
            'name' => 'elo_rating_change',
            'title' => 'Elo rating change',
            'description' => 'Calculate the Elo rating change for one or more games: expected score, points gained or lost, and the new rating. '
                . 'Uses the standard Elo formula with a K-factor (FIDE uses 40 for new/junior players, 20 for most players, 10 for players who have reached 2400).',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'rating' => ['type' => 'number', 'description' => 'Your current rating, e.g. 1500.'],
                    'games' => [
                        'type' => 'array',
                        'description' => 'Games played. Each has the opponent rating and your result.',
                        'minItems' => 1, 'maxItems' => 50,
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'opponent_rating' => ['type' => 'number'],
                                'result' => ['type' => 'string', 'enum' => ['win', 'draw', 'loss']],
                            ],
                            'required' => ['opponent_rating', 'result'],
                        ],
                    ],
                    'k_factor' => ['type' => 'number', 'description' => 'K-factor. Default 20.', 'default' => 20],
                    'fide_400_point_rule' => ['type' => 'boolean', 'description' => 'Count rating gaps above 400 as 400 (FIDE rule). Default true.', 'default' => true],
                ],
                'required' => ['rating', 'games'],
            ],
            'annotations' => $ro,
        ],
        [
            'name' => 'elo_win_probability',
            'title' => 'Elo win probability',
            'description' => 'Expected score (win probability counting draws as half) for two players from their Elo ratings.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'rating_a' => ['type' => 'number', 'description' => 'Rating of player A.'],
                    'rating_b' => ['type' => 'number', 'description' => 'Rating of player B.'],
                ],
                'required' => ['rating_a', 'rating_b'],
            ],
            'annotations' => $ro,
        ],
        [
            'name' => 'performance_rating',
            'title' => 'Tournament performance rating',
            'description' => 'Performance rating for an event from the opponents\' ratings and your total score. Returns the Elo-curve estimate (average opponent + rating difference for your score percentage) and the simple linear estimate.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'opponent_ratings' => ['type' => 'array', 'items' => ['type' => 'number'], 'minItems' => 1, 'maxItems' => 100],
                    'score' => ['type' => 'number', 'description' => 'Total points scored (win = 1, draw = 0.5).'],
                ],
                'required' => ['opponent_ratings', 'score'],
            ],
            'annotations' => $ro,
        ],
        [
            'name' => 'validate_fen',
            'title' => 'Validate and describe a FEN',
            'description' => 'Check a chess FEN string for errors (board shape, kings, pawns on back ranks, castling rights, en passant square, side not to move in check) and describe the position: board diagram, side to move, material count and piece list.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => ['fen' => ['type' => 'string', 'description' => 'FEN, e.g. rnbqkbnr/pppppppp/8/8/4P3/8/PPPP1PPP/RNBQKBNR b KQkq e3 0 1']],
                'required' => ['fen'],
            ],
            'annotations' => $ro,
        ],
        [
            'name' => 'explain_chess_move',
            'title' => 'Explain a move in algebraic notation',
            'description' => 'Translate a move in Standard Algebraic Notation (SAN), e.g. Nxe5+, O-O-O, exd6, e8=Q#, Rad1, into plain English, including captures, checks, castling, promotion, disambiguation and annotation symbols (!, ?, !?, ?!).',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'move' => ['type' => 'string', 'description' => 'A single SAN move.'],
                    'color' => ['type' => 'string', 'enum' => ['white', 'black'], 'description' => 'Optional: who played the move (for castling direction and wording).'],
                ],
                'required' => ['move'],
            ],
            'annotations' => $ro,
        ],
    ];
}

function cmc_call_tool(string $name, array $a): array
{
    try {
        switch ($name) {
            case 'elo_rating_change':   $r = cmc_tool_elo_change($a); break;
            case 'elo_win_probability': $r = cmc_tool_win_prob($a); break;
            case 'performance_rating':  $r = cmc_tool_performance($a); break;
            case 'validate_fen':        $r = cmc_tool_fen($a); break;
            case 'explain_chess_move':  $r = cmc_tool_san($a); break;
            default:
                return cmc_tool_error("Unknown tool: $name");
        }
    } catch (InvalidArgumentException $e) {
        return cmc_tool_error($e->getMessage());
    }
    [$text, $data] = $r;
    return [
        'content' => [['type' => 'text', 'text' => $text]],
        'structuredContent' => $data,
        'isError' => false,
    ];
}

function cmc_tool_error(string $msg): array
{
    return ['content' => [['type' => 'text', 'text' => 'Error: ' . $msg]], 'isError' => true];
}

function cmc_num($v, string $field, float $min = -INF, float $max = INF): float
{
    if (!is_int($v) && !is_float($v) && !(is_string($v) && is_numeric($v))) {
        throw new InvalidArgumentException("'$field' must be a number");
    }
    $f = (float)$v;
    if (!is_finite($f) || $f < $min || $f > $max) {
        throw new InvalidArgumentException("'$field' is out of range ($min to $max)");
    }
    return $f;
}

// ---------------------------------------------------------------------------
// Elo tools
// ---------------------------------------------------------------------------
function cmc_expected(float $ra, float $rb): float
{
    return 1.0 / (1.0 + 10 ** (($rb - $ra) / 400.0));
}

function cmc_tool_elo_change(array $a): array
{
    $rating = cmc_num($a['rating'] ?? null, 'rating', 0, 4000);
    $k = cmc_num($a['k_factor'] ?? 20, 'k_factor', 1, 100);
    $cap = !array_key_exists('fide_400_point_rule', $a) || (bool)$a['fide_400_point_rule'];
    $games = $a['games'] ?? null;
    if (!is_array($games) || $games === [] || count($games) > 50) {
        throw new InvalidArgumentException("'games' must be a list of 1-50 games");
    }
    $scoreMap = ['win' => 1.0, 'draw' => 0.5, 'loss' => 0.0];
    $rows = [];
    $total = 0.0; $exp = 0.0; $score = 0.0;
    foreach ($games as $i => $g) {
        $opp = cmc_num($g['opponent_rating'] ?? null, "games[$i].opponent_rating", 0, 4000);
        $res = strtolower((string)($g['result'] ?? ''));
        if (!isset($scoreMap[$res])) {
            throw new InvalidArgumentException("games[$i].result must be win, draw or loss");
        }
        $diff = $opp - $rating;
        if ($cap) {
            $diff = max(-400.0, min(400.0, $diff));
        }
        $e = 1.0 / (1.0 + 10 ** ($diff / 400.0));
        $change = $k * ($scoreMap[$res] - $e);
        $rows[] = ['opponent_rating' => $opp, 'result' => $res, 'expected_score' => round($e, 3), 'change' => round($change, 1)];
        $total += $change; $exp += $e; $score += $scoreMap[$res];
    }
    $new = $rating + $total;
    $lines = [];
    foreach ($rows as $r) {
        $lines[] = sprintf('- %s vs %d: expected %.2f, change %+.1f', $r['result'], $r['opponent_rating'], $r['expected_score'], $r['change']);
    }
    $text = sprintf("Rating %d, K=%s%s\n%s\nTotal: score %.1f / expected %.2f, change %+.1f, new rating %.1f.\nCalculator: %s/elo-rating-calculator/",
        $rating, $k, $cap ? ' (FIDE 400-point rule on)' : '', implode("\n", $lines), $score, $exp, $total, $new, CMC_SITE);
    return [$text, [
        'rating' => $rating, 'k_factor' => $k, 'fide_400_point_rule' => $cap, 'games' => $rows,
        'score' => $score, 'expected_score' => round($exp, 3), 'total_change' => round($total, 1),
        'new_rating' => round($new, 1), 'calculator_url' => CMC_SITE . '/elo-rating-calculator/',
    ]];
}

function cmc_tool_win_prob(array $a): array
{
    $ra = cmc_num($a['rating_a'] ?? null, 'rating_a', 0, 4000);
    $rb = cmc_num($a['rating_b'] ?? null, 'rating_b', 0, 4000);
    $ea = cmc_expected($ra, $rb);
    $text = sprintf("Player A (%d) expected score vs player B (%d): %.1f%%. Player B: %.1f%%.\n(Expected score counts a draw as half a point; it is not a pure win chance.)\nCalculator: %s/elo-rating-calculator/",
        $ra, $rb, $ea * 100, (1 - $ea) * 100, CMC_SITE);
    return [$text, ['rating_a' => $ra, 'rating_b' => $rb, 'expected_score_a' => round($ea, 4), 'expected_score_b' => round(1 - $ea, 4),
        'calculator_url' => CMC_SITE . '/elo-rating-calculator/']];
}

function cmc_tool_performance(array $a): array
{
    $opps = $a['opponent_ratings'] ?? null;
    if (!is_array($opps) || $opps === [] || count($opps) > 100) {
        throw new InvalidArgumentException("'opponent_ratings' must be a list of 1-100 ratings");
    }
    $vals = [];
    foreach ($opps as $i => $o) {
        $vals[] = cmc_num($o, "opponent_ratings[$i]", 0, 4000);
    }
    $n = count($vals);
    $score = cmc_num($a['score'] ?? null, 'score', 0, $n);
    if (fmod($score * 2, 1.0) != 0.0) {
        throw new InvalidArgumentException("'score' must be a multiple of 0.5");
    }
    $avg = array_sum($vals) / $n;
    $p = $score / $n;
    $pc = min(max($p, 0.01), 0.99); // cap a perfect/zero score at 99%/1% (about +/-800)
    $dp = -400.0 * log10(1.0 / $pc - 1.0);
    $tpr = $avg + $dp;
    $linear = $avg + 400.0 * ($score - ($n - $score)) / $n;
    $note = ($p == 1.0 || $p == 0.0) ? ' A 100% or 0% score has no finite Elo performance; it is capped at 99%/1%.' : '';
    $text = sprintf("%d games, score %.1f (%.1f%%), average opponent %.0f.\nPerformance rating (Elo curve): %.0f (rating difference %+.0f).\nLinear estimate (avg + 400*(W-L)/N): %.0f.%s",
        $n, $score, $p * 100, $avg, $tpr, $dp, $linear, $note);
    return [$text, ['games' => $n, 'score' => $score, 'percentage' => round($p * 100, 1), 'average_opponent' => round($avg, 1),
        'rating_difference' => round($dp), 'performance_rating' => round($tpr), 'linear_estimate' => round($linear)]];
}

// ---------------------------------------------------------------------------
// FEN tool
// ---------------------------------------------------------------------------
function cmc_tool_fen(array $a): array
{
    $fen = trim((string)($a['fen'] ?? ''));
    if ($fen === '' || strlen($fen) > 120) {
        throw new InvalidArgumentException("'fen' must be a FEN string");
    }
    $errors = []; $warnings = [];
    $parts = preg_split('/\s+/', $fen);
    if (count($parts) < 4 || count($parts) > 6) {
        $errors[] = 'A FEN needs 6 space-separated fields (placement, side, castling, en passant, halfmove, fullmove); found ' . count($parts) . '.';
    }
    if (count($parts) === 4) {
        $warnings[] = 'Halfmove and fullmove counters are missing; assuming 0 and 1.';
    }
    [$place, $side, $castle, $ep] = array_pad($parts, 4, '');
    $half = $parts[4] ?? '0';
    $full = $parts[5] ?? '1';

    // Board: $board[rank 0..7 from rank 8 down][file 0..7]
    $board = [];
    $ranks = explode('/', $place);
    if (count($ranks) !== 8) {
        $errors[] = 'Piece placement must have 8 ranks separated by "/"; found ' . count($ranks) . '.';
    }
    foreach (array_slice($ranks, 0, 8) as $ri => $row) {
        $cells = [];
        foreach (str_split($row) as $ch) {
            if (ctype_digit($ch) && $ch >= '1' && $ch <= '8') {
                for ($j = 0; $j < (int)$ch; $j++) $cells[] = '.';
            } elseif (strpos('pnbrqkPNBRQK', $ch) !== false) {
                $cells[] = $ch;
            } else {
                $errors[] = sprintf('Invalid character "%s" on rank %d.', $ch, 8 - $ri);
            }
        }
        if (count($cells) !== 8) {
            $errors[] = sprintf('Rank %d has %d squares instead of 8.', 8 - $ri, count($cells));
        }
        $board[$ri] = array_pad(array_slice($cells, 0, 8), 8, '.');
    }
    for ($ri = count($board); $ri < 8; $ri++) $board[$ri] = array_fill(0, 8, '.');

    $count = array_fill_keys(str_split('pnbrqkPNBRQK'), 0);
    foreach ($board as $ri => $row) {
        foreach ($row as $fi => $p) {
            if ($p === '.') continue;
            $count[$p]++;
            if (($p === 'P' || $p === 'p') && ($ri === 0 || $ri === 7)) {
                $errors[] = 'Pawn on ' . cmc_sq($fi, $ri) . ' (pawns cannot stand on the 1st or 8th rank).';
            }
        }
    }
    if ($count['K'] !== 1) $errors[] = "White must have exactly one king (found {$count['K']}).";
    if ($count['k'] !== 1) $errors[] = "Black must have exactly one king (found {$count['k']}).";
    if ($count['P'] > 8) $errors[] = 'White has more than 8 pawns.';
    if ($count['p'] > 8) $errors[] = 'Black has more than 8 pawns.';
    foreach (['w' => 'PNBRQ', 'b' => 'pnbrq'] as $c => $set) {
        $n = 0; foreach (str_split($set) as $p) $n += $count[$p];
        if ($n > 15) $errors[] = ($c === 'w' ? 'White' : 'Black') . ' has more than 16 pieces.';
    }

    if ($side !== 'w' && $side !== 'b') {
        $errors[] = 'Side to move must be "w" or "b".';
    }
    if (!preg_match('/^(-|K?Q?k?q?)$/', $castle) || $castle === '') {
        $errors[] = 'Castling field must be "-" or a combination of KQkq in that order.';
    } else {
        $need = ['K' => [[4, 7, 'K'], [7, 7, 'R']], 'Q' => [[4, 7, 'K'], [0, 7, 'R']],
                 'k' => [[4, 0, 'k'], [7, 0, 'r']], 'q' => [[4, 0, 'k'], [0, 0, 'r']]];
        foreach (str_split($castle === '-' ? '' : $castle) as $c) {
            foreach ($need[$c] as [$f, $r, $p]) {
                if ($board[$r][$f] !== $p) {
                    $errors[] = "Castling right \"$c\" is set but the king or rook is not on its starting square.";
                    break;
                }
            }
        }
    }
    if ($ep !== '-') {
        if (!preg_match('/^[a-h][36]$/', $ep)) {
            $errors[] = 'En passant square must be "-" or a square on rank 3 or 6.';
        } else {
            $f = ord($ep[0]) - 97;
            if ($side === 'w' && $ep[1] === '6') {
                if ($board[3][$f] !== 'p' || $board[2][$f] !== '.' || $board[1][$f] !== '.') $errors[] = "En passant square $ep does not match a black pawn that just moved two squares.";
            } elseif ($side === 'b' && $ep[1] === '3') {
                if ($board[4][$f] !== 'P' || $board[5][$f] !== '.' || $board[6][$f] !== '.') $errors[] = "En passant square $ep does not match a white pawn that just moved two squares.";
            } elseif ($side === 'w' || $side === 'b') {
                $errors[] = "En passant square $ep is on the wrong rank for the side to move.";
            }
        }
    }
    if (!ctype_digit($half)) $errors[] = 'Halfmove clock must be a non-negative integer.';
    if (!ctype_digit($full) || (int)$full < 1) $errors[] = 'Fullmove number must be a positive integer.';

    $inCheck = ['w' => false, 'b' => false];
    if ($count['K'] === 1 && $count['k'] === 1) {
        $inCheck['w'] = cmc_king_attacked($board, 'w');
        $inCheck['b'] = cmc_king_attacked($board, 'b');
        if ($side === 'w' && $inCheck['b']) $errors[] = 'Black is in check but it is White to move (illegal position).';
        if ($side === 'b' && $inCheck['w']) $errors[] = 'White is in check but it is Black to move (illegal position).';
    }

    $diagram = [];
    foreach ($board as $ri => $row) $diagram[] = (8 - $ri) . ' ' . implode(' ', $row);
    $diagram[] = '  a b c d e f g h';
    $val = ['p' => 1, 'n' => 3, 'b' => 3, 'r' => 5, 'q' => 9];
    $mw = 0; $mb = 0;
    foreach ($val as $p => $v) { $mw += $count[strtoupper($p)] * $v; $mb += $count[$p] * $v; }
    $names = ['K' => 'king', 'Q' => 'queen', 'R' => 'rook', 'B' => 'bishop', 'N' => 'knight', 'P' => 'pawn'];
    $pieces = ['white' => [], 'black' => []];
    foreach ($board as $ri => $row) foreach ($row as $fi => $p) {
        if ($p === '.') continue;
        $pieces[ctype_upper($p) ? 'white' : 'black'][] = $names[strtoupper($p)] . ' ' . cmc_sq($fi, $ri);
    }
    $valid = $errors === [];
    $toMove = $side === 'b' ? 'Black' : 'White';
    $checkTxt = ($inCheck[$side === 'b' ? 'b' : 'w'] ? "$toMove is in check. " : '');
    $text = ($valid ? "Valid FEN. " : "Invalid FEN:\n- " . implode("\n- ", $errors) . "\n")
        . ($warnings ? 'Note: ' . implode(' ', $warnings) . "\n" : '')
        . "\n" . implode("\n", $diagram) . "\n\n"
        . "$toMove to move. {$checkTxt}Material (P=1,N/B=3,R=5,Q=9): White $mw, Black $mb (" . sprintf('%+d', $mw - $mb) . ").\n"
        . "Castling: " . ($castle === '-' || $castle === '' ? 'none' : $castle) . ". En passant: $ep. Move $full, halfmove clock $half.\n"
        . "Analyse this position: " . CMC_SITE . "/";
    return [$text, [
        'valid' => $valid, 'errors' => $errors, 'warnings' => $warnings, 'side_to_move' => strtolower($toMove),
        'in_check' => $inCheck[$side === 'b' ? 'b' : 'w'], 'castling' => $castle, 'en_passant' => $ep,
        'halfmove_clock' => ctype_digit($half) ? (int)$half : null, 'fullmove_number' => ctype_digit($full) ? (int)$full : null,
        'material' => ['white' => $mw, 'black' => $mb], 'pieces' => $pieces, 'diagram' => implode("\n", $diagram),
        'analysis_url' => CMC_SITE . '/',
    ]];
}

function cmc_sq(int $file, int $rankIdx): string
{
    return chr(97 + $file) . (8 - $rankIdx);
}

/** Is the king of $color ('w'|'b') attacked by the opponent? $board[rankIdx 0=rank8][file]. */
function cmc_king_attacked(array $b, string $color): bool
{
    $king = $color === 'w' ? 'K' : 'k';
    $kr = $kf = -1;
    foreach ($b as $r => $row) foreach ($row as $f => $p) if ($p === $king) { $kr = $r; $kf = $f; }
    if ($kr < 0) return false;
    $enemy = fn(string $p) => $p !== '.' && ($color === 'w' ? ctype_lower($p) : ctype_upper($p));
    $is = fn(string $p, string $t) => $enemy($p) && strtolower($p) === $t;
    $at = fn(int $r, int $f) => ($r >= 0 && $r < 8 && $f >= 0 && $f < 8) ? $b[$r][$f] : null;
    // pawns: a black pawn attacks downward (towards higher rankIdx); white pawn upward
    $pr = $color === 'w' ? $kr - 1 : $kr + 1;
    foreach ([-1, 1] as $df) { $p = $at($pr, $kf + $df); if ($p !== null && $is($p, 'p')) return true; }
    foreach ([[1,2],[2,1],[-1,2],[-2,1],[1,-2],[2,-1],[-1,-2],[-2,-1]] as [$dr, $df]) {
        $p = $at($kr + $dr, $kf + $df); if ($p !== null && $is($p, 'n')) return true;
    }
    foreach ([[1,0],[-1,0],[0,1],[0,-1],[1,1],[1,-1],[-1,1],[-1,-1]] as [$dr, $df]) {
        $p = $at($kr + $dr, $kf + $df); if ($p !== null && $is($p, 'k')) return true;
        $diag = $dr !== 0 && $df !== 0;
        for ($i = 1; $i < 8; $i++) {
            $p = $at($kr + $dr * $i, $kf + $df * $i);
            if ($p === null) break;
            if ($p === '.') continue;
            if ($is($p, 'q') || ($diag ? $is($p, 'b') : $is($p, 'r'))) return true;
            break;
        }
    }
    return false;
}

// ---------------------------------------------------------------------------
// SAN explainer
// ---------------------------------------------------------------------------
function cmc_tool_san(array $a): array
{
    $raw = trim((string)($a['move'] ?? ''));
    $color = in_array($a['color'] ?? null, ['white', 'black'], true) ? $a['color'] : null;
    if ($raw === '' || strlen($raw) > 20) {
        throw new InvalidArgumentException("'move' must be a single SAN move such as Nf3");
    }
    $m = preg_replace('/^\d+\.(\.\.)?\s*/', '', $raw); // strip move numbers "12." / "12..."
    $annos = ['!!' => 'a brilliant move', '??' => 'a blunder', '!?' => 'an interesting move', '?!' => 'a dubious move', '!' => 'a good move', '?' => 'a mistake'];
    $anno = null;
    foreach ($annos as $sym => $desc) {
        if (str_ends_with($m, $sym)) { $anno = [$sym, $desc]; $m = substr($m, 0, -strlen($sym)); break; }
    }
    $suffix = null;
    if (str_ends_with($m, '#')) { $suffix = 'checkmate'; $m = substr($m, 0, -1); }
    elseif (str_ends_with($m, '++')) { $suffix = 'checkmate'; $m = substr($m, 0, -2); }
    elseif (str_ends_with($m, '+')) { $suffix = 'check'; $m = substr($m, 0, -1); }
    $who = $color ? ucfirst($color) : 'The player';
    $names = ['K' => 'king', 'Q' => 'queen', 'R' => 'rook', 'B' => 'bishop', 'N' => 'knight'];
    $data = ['move' => $raw, 'piece' => null, 'from_hint' => null, 'to' => null, 'capture' => false,
             'castling' => null, 'promotion' => null, 'check' => $suffix === 'check', 'checkmate' => $suffix === 'checkmate',
             'annotation' => $anno[0] ?? null];

    $mm = str_replace('0', 'O', $m);
    if ($mm === 'O-O-O' || $mm === 'O-O') {
        $long = $mm === 'O-O-O';
        $data['castling'] = $long ? 'queenside' : 'kingside';
        $data['piece'] = 'king';
        $where = '';
        if ($color) {
            $r = $color === 'white' ? '1' : '8';
            $where = $long ? " (king e{$r}→c{$r}, rook a{$r}→d{$r})" : " (king e{$r}→g{$r}, rook h{$r}→f{$r})";
        }
        $sentence = "$who castles " . ($long ? 'queenside (long castling)' : 'kingside (short castling)') . $where;
    } elseif (preg_match('/^([KQRBN])([a-h])?([1-8])?(x)?([a-h][1-8])$/', $m, $g)) {
        $data['piece'] = $names[$g[1]];
        $data['capture'] = $g[4] === 'x';
        $data['to'] = $g[5];
        $from = ($g[2] ?? '') . ($g[3] ?? '');
        $data['from_hint'] = $from !== '' ? $from : null;
        $dis = '';
        if ($from !== '') {
            $dis = strlen($from) === 2 ? " on $from" : (ctype_alpha($from) ? " on the $from-file" : " on rank $from");
        }
        $sentence = "$who's {$names[$g[1]]}$dis " . ($data['capture'] ? "captures on {$g[5]}" : "moves to {$g[5]}");
        if ($from !== '') $sentence .= " (the extra \"$from\" says which {$names[$g[1]]} moves, because two could reach that square)";
    } elseif (preg_match('/^([a-h])(?:(x)([a-h]))?([1-8])(?:=?([QRBN]))?(\s*e\.?p\.?)?$/', $m, $g)) {
        $data['piece'] = 'pawn';
        $data['capture'] = ($g[2] ?? '') === 'x';
        $to = ($data['capture'] ? $g[3] : $g[1]) . $g[4];
        $data['to'] = $to;
        if ($data['capture']) $data['from_hint'] = $g[1];
        $promo = $g[5] ?? '';
        $rank = $g[4];
        if ($promo === '' && ($rank === '8' || $rank === '1')) {
            throw new InvalidArgumentException("A pawn move to rank $rank must promote, e.g. {$m}=Q");
        }
        if ($promo !== '' && $rank !== '8' && $rank !== '1') {
            throw new InvalidArgumentException('Promotion is only possible on rank 1 or 8');
        }
        if ($color !== null) {
            $last = $color === 'white' ? '8' : '1';
            if (($rank === '8' || $rank === '1') && $rank !== $last) {
                throw new InvalidArgumentException(ucfirst($color) . " pawns promote on rank $last, not rank $rank");
            }
            if (!empty($g[6]) && $rank !== ($color === 'white' ? '6' : '3')) {
                throw new InvalidArgumentException(ucfirst($color) . ' captures en passant onto rank ' . ($color === 'white' ? '6' : '3'));
            }
        }
        $sentence = $data['capture'] ? "$who's pawn on the {$g[1]}-file captures on $to" : "$who's pawn moves to $to";
        if (!empty($g[6])) $sentence .= ' en passant';
        if ($promo !== '') { $data['promotion'] = $names[$promo]; $sentence .= " and promotes to a {$names[$promo]}"; }
    } else {
        throw new InvalidArgumentException("Could not read \"$raw\" as SAN. Examples: e4, Nf3, exd5, Bxf7+, O-O, e8=Q#, Rad1");
    }
    if ($suffix === 'check') $sentence .= ', giving check';
    if ($suffix === 'checkmate') $sentence .= ', delivering checkmate';
    $sentence .= '.';
    if ($anno) $sentence .= " The \"{$anno[0]}\" marks it as {$anno[1]}.";
    $sentence .= "\nNotation guide: " . CMC_SITE . '/blog/chess-notation-explained/';
    $data['explanation'] = strtok($sentence, "\n");
    return [$sentence, $data];
}
