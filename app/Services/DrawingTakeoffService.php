<?php

namespace App\Services;

use App\Models\TakeoffSheet;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Reads an uploaded construction drawing (PDF or image) with Claude and
 * returns a quantity takeoff in the same shape as the manual takeoff sheet:
 * sections -> items (element, L, W, H, count, quantity, unit, rebar fields).
 */
class DrawingTakeoffService
{
    private const API_URL = 'https://api.anthropic.com/v1/messages';
    private const API_VERSION = '2026-10-21';

    public const ALLOWED_UNITS = ['m', 'm2', 'm3', 'kg', 'ton', 'pcs', 'ls'];

    /**
     * @return array{drawing_summary:string, scale_notes:string, assumptions:array, sections:array}
     */
    public function analyze(string $filePath, string $mimeType, TakeoffSheet $sheet, ?string $userNotes = null): array
    {
        $apiKey = config('services.anthropic.key');
        if (!$apiKey) {
            throw new RuntimeException('ANTHROPIC_API_KEY is not set in .env. Add it, then run "php artisan config:clear".');
        }

        $isRebar = $this->isRebarSheet($sheet);
        $data = base64_encode(file_get_contents($filePath));

        $fileBlock = $mimeType === 'application/pdf'
            ? ['type' => 'document', 'source' => ['type' => 'base64', 'media_type' => 'application/pdf', 'data' => $data]]
            : ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $mimeType, 'data' => $data]];

        $payload = [
            'model' => config('services.anthropic.model', 'claude-opus-5-5'),
            'max_tokens' => 16000,
            'output_config' => [
                'effort' => 'high',
                'format' => ['type' => 'json_schema', 'schema' => $this->schema()],
            ],
            // On a safety decline, let the API retry on a fallback model automatically.
            'fallbacks' => 'default',
            'system' => $this->systemPrompt($isRebar),
            'messages' => [[
                'role' => 'user',
                'content' => [
                    $fileBlock,
                    ['type' => 'text', 'text' => $this->userPrompt($sheet, $userNotes)],
                ],
            ]],
        ];

        @set_time_limit(660);

        // Retry overloaded / rate-limited / server errors a couple of times.
        $response = null;
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $response = Http::withHeaders([
                    'x-api-key' => $apiKey,
                    'anthropic-version' => self::API_VERSION,
                    'anthropic-beta' => 'server-side-fallback-2026-07-01',
                ])
                ->timeout(600)
                ->post(self::API_URL, $payload);

            if (!in_array($response->status(), [429, 500, 502, 503, 529], true) || $attempt === 3) {
                break;
            }
            sleep((int) ($response->header('retry-after') ?: 5 * $attempt));
        }

        if ($response->failed()) {
            $msg = $response->json('error.message') ?? $response->body();
            throw new RuntimeException('Claude API error (' . $response->status() . '): ' . $msg);
        }

        $stopReason = $response->json('stop_reason');
        if ($stopReason === 'refusal') {
            throw new RuntimeException('Claude declined to read this drawing. Try a different file or page.');
        }
        if ($stopReason === 'max_tokens') {
            throw new RuntimeException('The drawing has too many items for one pass. Upload fewer sheets/pages at a time.');
        }

        $text = collect($response->json('content', []))
            ->where('type', 'text')
            ->pluck('text')
            ->implode('');

        $result = json_decode($text, true);
        if (!is_array($result) || !isset($result['sections'])) {
            throw new RuntimeException('Could not read the takeoff result from Claude. Please try again.');
        }

        return $this->normalize($result, $isRebar);
    }

    public function isRebarSheet(TakeoffSheet $sheet): bool
    {
        return strtolower((string) $sheet->sheet_type) === 'rebar_schedule'
            || strtolower((string) $sheet->category) === 'rebar';
    }

    /** Unit weight of a rebar (kg/m) = d² / 162. */
    public static function rebarKgPerMeter(float $dia): float
    {
        return $dia > 0 ? ($dia * $dia) / 162 : 0;
    }

    private function systemPrompt(bool $isRebar): string
    {
        $common = <<<TXT
You are an experienced construction quantity surveyor. You read construction drawings (plans, sections,
elevations, schedules, details) and prepare a quantity takeoff sheet, the way a QS would in Excel.

How to work:
- Read every dimension, grid line, schedule table, legend and note on the drawing before measuring.
- Drawing dimensions are usually in millimetres; convert all lengths to METRES in the output.
- Group items into sections by work type or element (e.g. "Excavation", "Footings", "Columns", "Beams",
  "Slabs", "Blockwork", "Plastering"), in the order they are built.
- One row per measured element or location (e.g. "F1 footing - Grid A/1"). Use the drawing's own marks.
- Put each dimension as a number or a simple arithmetic formula in metres (e.g. "1.2", "2*0.6+0.15").
  Only digits, ".", "+", "-", "*", "/", "(", ")" are allowed. Use "" when a dimension does not apply.
- "count" is the number of identical elements (a number or formula). Use "1" when there is one.
- "quantity" must equal length x width x height x count for the dimensions you filled in.
- Only measure what the drawing shows. If a dimension is unreadable or missing, do not invent it:
  make your best reasonable estimate, mark it in that row's "notes", and list it in "assumptions".
- Header rows (is_header = true) are sub-titles inside a section; leave their numbers empty/0.
TXT;

        if ($isRebar) {
            return $common . <<<TXT


This is a REBAR SCHEDULE (bar bending schedule) sheet:
- One row per bar mark / bar type per element (e.g. "C1 - main bars", "C1 - ties").
- Fill bar_dia (mm, e.g. 8, 10, 12, 16, 20, 25, 32), bar_length (cutting length of ONE bar in metres,
  including laps, hooks and bends), no_of_bar (bars per member) and count (number of members).
- Leave length/width/height as "". Unit is "kg". quantity = bar_length * no_of_bar * count * bar_dia^2/162.
TXT;
        }

        return $common . <<<TXT


Units: use "m3" for concrete, excavation and fill; "m2" for formwork, plaster, paint, tiling, slabs-on-grade
membrane, blockwork faces; "m" for linear items (skirting, kerbs, pipes); "pcs" for counted items (doors,
windows, fixtures); "kg"/"ton" for steel; "ls" for lump sums. Set bar_dia, bar_length, no_of_bar to 0 for non-rebar rows.
TXT;
    }

    private function userPrompt(TakeoffSheet $sheet, ?string $userNotes): string
    {
        $lines = [
            'Prepare the quantity takeoff for the attached drawing.',
            'Takeoff sheet: ' . $sheet->title,
            'Sheet type: ' . ($sheet->sheet_type ?: 'standard'),
        ];
        if ($sheet->discipline) $lines[] = 'Discipline: ' . $sheet->discipline;
        if ($sheet->category) $lines[] = 'Category: ' . $sheet->category;
        if ($sheet->measurement_std) $lines[] = 'Measurement standard: ' . $sheet->measurement_std;
        if ($sheet->project?->name) $lines[] = 'Project: ' . $sheet->project->name;
        if ($userNotes) $lines[] = "Instructions from the estimator:\n" . $userNotes;

        return implode("\n", $lines);
    }

    private function schema(): array
    {
        $str = ['type' => 'string'];
        $num = ['type' => 'number'];

        $item = [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['element', 'is_header', 'length', 'width', 'height', 'count', 'quantity', 'unit',
                'bar_dia', 'bar_length', 'no_of_bar', 'notes'],
            'properties' => [
                'element' => $str,
                'is_header' => ['type' => 'boolean'],
                'length' => $str,
                'width' => $str,
                'height' => $str,
                'count' => $str,
                'quantity' => $num,
                'unit' => ['type' => 'string', 'enum' => self::ALLOWED_UNITS],
                'bar_dia' => $num,
                'bar_length' => $num,
                'no_of_bar' => $num,
                'notes' => $str,
            ],
        ];

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['drawing_summary', 'scale_notes', 'assumptions', 'sections'],
            'properties' => [
                'drawing_summary' => $str,
                'scale_notes' => $str,
                'assumptions' => ['type' => 'array', 'items' => $str],
                'sections' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['name', 'items'],
                        'properties' => [
                            'name' => $str,
                            'items' => ['type' => 'array', 'items' => $item],
                        ],
                    ],
                ],
            ],
        ];
    }

    /** Clean the model output and recompute quantities so they always match the dimensions. */
    private function normalize(array $result, bool $isRebar): array
    {
        $sections = [];
        foreach ($result['sections'] ?? [] as $section) {
            $items = [];
            foreach ($section['items'] ?? [] as $it) {
                $row = [
                    'element' => mb_substr(trim((string) ($it['element'] ?? '')), 0, 255),
                    'is_header' => (bool) ($it['is_header'] ?? false),
                    'length' => self::cleanExpr($it['length'] ?? ''),
                    'width' => self::cleanExpr($it['width'] ?? ''),
                    'height' => self::cleanExpr($it['height'] ?? ''),
                    'count' => self::cleanExpr($it['count'] ?? '') ?: '1',
                    'unit' => in_array($it['unit'] ?? '', self::ALLOWED_UNITS, true) ? $it['unit'] : ($isRebar ? 'kg' : 'm3'),
                    'bar_dia' => (float) ($it['bar_dia'] ?? 0),
                    'bar_length' => (float) ($it['bar_length'] ?? 0),
                    'no_of_bar' => (float) ($it['no_of_bar'] ?? 0),
                    'notes' => (string) ($it['notes'] ?? ''),
                    'quantity' => (float) ($it['quantity'] ?? 0),
                ];
                if ($row['element'] === '') continue;
                if (!$row['is_header']) {
                    $row['quantity'] = self::computeQuantity($row, $isRebar) ?? $row['quantity'];
                }
                $items[] = $row;
            }
            if ($items) {
                $sections[] = ['name' => mb_substr(trim((string) ($section['name'] ?? 'Section')), 0, 255) ?: 'Section', 'items' => $items];
            }
        }

        return [
            'drawing_summary' => (string) ($result['drawing_summary'] ?? ''),
            'scale_notes' => (string) ($result['scale_notes'] ?? ''),
            'assumptions' => array_values(array_filter(array_map('strval', $result['assumptions'] ?? []))),
            'sections' => $sections,
        ];
    }

    public static function computeQuantity(array $row, bool $isRebar): ?float
    {
        $count = self::evalExpr($row['count'] ?? '1') ?? 1.0;

        if ($isRebar || ($row['bar_dia'] ?? 0) > 0) {
            $dia = (float) ($row['bar_dia'] ?? 0);
            $len = (float) ($row['bar_length'] ?? 0);
            $bars = (float) ($row['no_of_bar'] ?? 0);
            if ($dia > 0 && $len > 0 && $bars > 0) {
                return round($len * $bars * $count * self::rebarKgPerMeter($dia), 3);
            }
            return null;
        }

        $factors = [];
        foreach (['length', 'width', 'height'] as $k) {
            $v = self::evalExpr($row[$k] ?? '');
            if ($v !== null) $factors[] = $v;
        }
        if (!$factors) {
            return ($row['unit'] ?? '') === 'pcs' || ($row['unit'] ?? '') === 'ls' ? round($count, 3) : null;
        }

        return round(array_product($factors) * $count, 3);
    }

    /** Keep only safe arithmetic characters. */
    public static function cleanExpr($expr): string
    {
        return trim(preg_replace('/[^0-9.+\-*\/() ]/', '', (string) $expr));
    }

    /** Evaluate a simple arithmetic expression without eval(). */
    public static function evalExpr($expr): ?float
    {
        $expr = str_replace(' ', '', self::cleanExpr($expr));
        if ($expr === '') return null;
        if (is_numeric($expr)) return (float) $expr;

        $tokens = preg_split('/([+\-*\/()])/', $expr, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        $pos = 0;
        try {
            $value = self::parseSum($tokens, $pos);
        } catch (\Throwable $e) {
            return null;
        }
        return $pos === count($tokens) ? $value : null;
    }

    private static function parseSum(array $t, int &$p): float
    {
        $v = self::parseProduct($t, $p);
        while ($p < count($t) && ($t[$p] === '+' || $t[$p] === '-')) {
            $op = $t[$p++];
            $r = self::parseProduct($t, $p);
            $v = $op === '+' ? $v + $r : $v - $r;
        }
        return $v;
    }

    private static function parseProduct(array $t, int &$p): float
    {
        $v = self::parseFactor($t, $p);
        while ($p < count($t) && ($t[$p] === '*' || $t[$p] === '/')) {
            $op = $t[$p++];
            $r = self::parseFactor($t, $p);
            if ($op === '/' && $r == 0) throw new RuntimeException('div0');
            $v = $op === '*' ? $v * $r : $v / $r;
        }
        return $v;
    }

    private static function parseFactor(array $t, int &$p): float
    {
        if (!isset($t[$p])) throw new RuntimeException('eof');
        $tok = $t[$p++];
        if ($tok === '-') return -self::parseFactor($t, $p);
        if ($tok === '(') {
            $v = self::parseSum($t, $p);
            if (($t[$p++] ?? null) !== ')') throw new RuntimeException('paren');
            return $v;
        }
        if (!is_numeric($tok)) throw new RuntimeException('nan');
        return (float) $tok;
    }
}
