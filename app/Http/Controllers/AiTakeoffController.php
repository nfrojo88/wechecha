<?php

namespace App\Http\Controllers;

use App\Models\TakeoffEditRequest;
use App\Models\TakeoffItem;
use App\Models\TakeoffSheet;
use App\Services\DrawingTakeoffService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * AI takeoff: upload a drawing -> Claude reads it -> review the rows -> import into the takeoff sheet.
 */
class AiTakeoffController extends Controller
{
    private const CACHE_TTL_MINUTES = 240;

    public function __construct(private DrawingTakeoffService $service)
    {
        $this->middleware('auth');
    }

    /** Step 1: upload the drawing and let Claude read it. */
    public function analyze(Request $request, TakeoffSheet $takeoff)
    {
        $this->checkEditPermission($takeoff);

        $request->validate([
            'drawing' => 'required|file|mimes:pdf,png,jpg,jpeg,webp|max:30720',
            'notes' => 'nullable|string|max:3000',
        ]);

        $file = $request->file('drawing');
        $mime = $file->getMimeType();
        if ($mime !== 'application/pdf' && $file->getSize() > 5 * 1024 * 1024) {
            return back()->with('error', 'Images must be under 5 MB. Export the drawing as PDF for larger files.');
        }

        $path = $file->store('takeoff-drawings/' . $takeoff->id);

        try {
            $result = $this->service->analyze(
                storage_path('app/' . $path),
                $mime,
                $takeoff->loadMissing('project'),
                $request->input('notes')
            );
        } catch (\Throwable $e) {
            report($e);
            return back()->with('error', 'AI takeoff failed: ' . $e->getMessage());
        }

        if (empty($result['sections'])) {
            return back()->with('error', 'Claude could not find any measurable items on this drawing.');
        }

        $token = (string) Str::uuid();
        Cache::put($this->cacheKey($takeoff, $token), $result + [
            'file_name' => $file->getClientOriginalName(),
            'file_path' => $path,
            'user_id' => auth()->id(),
        ], now()->addMinutes(self::CACHE_TTL_MINUTES));

        return redirect()->route('takeoff.ai.review', [$takeoff, $token]);
    }

    /** Step 2: show the AI result in an editable table. */
    public function review(TakeoffSheet $takeoff, string $token)
    {
        $this->checkEditPermission($takeoff);
        $result = Cache::get($this->cacheKey($takeoff, $token));
        if (!$result) {
            return redirect()->route('takeoff.show', $takeoff)->with('error', 'AI takeoff result expired. Please upload the drawing again.');
        }

        $isRebar = $this->service->isRebarSheet($takeoff);
        $units = DrawingTakeoffService::ALLOWED_UNITS;

        return view('takeoff.ai-review', compact('takeoff', 'token', 'result', 'isRebar', 'units'));
    }

    /** Step 3: import the reviewed rows as sections + items. */
    public function import(Request $request, TakeoffSheet $takeoff, string $token)
    {
        $this->checkEditPermission($takeoff);
        $cached = Cache::get($this->cacheKey($takeoff, $token));
        if (!$cached) {
            return redirect()->route('takeoff.show', $takeoff)->with('error', 'AI takeoff result expired. Please upload the drawing again.');
        }

        // Rows are posted as one JSON field so large takeoffs don't hit PHP's max_input_vars.
        $request->validate(['payload' => 'required|string']);
        $decoded = json_decode($request->input('payload'), true);
        if (!is_array($decoded)) {
            return back()->with('error', 'Could not read the reviewed rows. Please try again.');
        }

        $validated = Validator::make(['sections' => $decoded], [
            'sections' => 'required|array',
            'sections.*.name' => 'required|string|max:255',
            'sections.*.items' => 'nullable|array',
            'sections.*.items.*.include' => 'nullable',
            'sections.*.items.*.element' => 'required|string|max:255',
            'sections.*.items.*.is_header' => 'nullable',
            'sections.*.items.*.length' => 'nullable|string|max:255',
            'sections.*.items.*.width' => 'nullable|string|max:255',
            'sections.*.items.*.height' => 'nullable|string|max:255',
            'sections.*.items.*.count' => 'nullable|string|max:255',
            'sections.*.items.*.quantity' => 'nullable|numeric|min:0',
            'sections.*.items.*.unit' => 'nullable|string|max:20',
            'sections.*.items.*.bar_dia' => 'nullable|numeric|min:0',
            'sections.*.items.*.bar_length' => 'nullable|numeric|min:0',
            'sections.*.items.*.no_of_bar' => 'nullable|numeric|min:0',
            'sections.*.items.*.unit_rate' => 'nullable|numeric|min:0',
        ])->validate();

        $isRebar = $this->service->isRebarSheet($takeoff);
        $sectionCount = 0;
        $itemCount = 0;

        DB::transaction(function () use ($validated, $takeoff, $isRebar, $cached, &$sectionCount, &$itemCount) {
            $nextSectionOrder = (int) $takeoff->sections()->max('sort_order') + 1;

            foreach ($validated['sections'] as $sec) {
                $rows = array_filter($sec['items'] ?? [], fn ($r) => !empty($r['include']));
                if (!$rows) continue;

                $section = $takeoff->sections()->create([
                    'name' => $sec['name'],
                    'sort_order' => $nextSectionOrder++,
                ]);
                $sectionCount++;

                $order = 0;
                foreach ($rows as $r) {
                    $isHeader = !empty($r['is_header']);
                    $row = [
                        'length' => DrawingTakeoffService::cleanExpr($r['length'] ?? ''),
                        'width' => DrawingTakeoffService::cleanExpr($r['width'] ?? ''),
                        'height' => DrawingTakeoffService::cleanExpr($r['height'] ?? ''),
                        'count' => DrawingTakeoffService::cleanExpr($r['count'] ?? '') ?: '1',
                        'unit' => $r['unit'] ?? ($isRebar ? 'kg' : 'm3'),
                        'bar_dia' => (float) ($r['bar_dia'] ?? 0),
                        'bar_length' => (float) ($r['bar_length'] ?? 0),
                        'no_of_bar' => (float) ($r['no_of_bar'] ?? 0),
                    ];

                    $qty = $isHeader ? 0 : (float) ($r['quantity'] ?? 0);
                    $rate = isset($r['unit_rate']) && $r['unit_rate'] !== '' ? (float) $r['unit_rate'] : null;
                    $countVal = DrawingTakeoffService::evalExpr($row['count']) ?? 1;

                    TakeoffItem::create([
                        'takeoff_sheet_id' => $takeoff->id,
                        'takeoff_section_id' => $section->id,
                        'element' => $r['element'],
                        'is_header' => $isHeader,
                        'count' => (int) round($countVal),
                        'result_quantity' => $qty,
                        'result_unit' => $isHeader ? null : $row['unit'],
                        'unit_rate' => $rate,
                        'total_cost' => $rate !== null ? $qty * $rate : null,
                        'sort_order' => $order++,
                        'calculation_data' => [
                            'length' => $row['length'] !== '' ? $row['length'] : null,
                            'width' => $row['width'] !== '' ? $row['width'] : null,
                            'height' => $row['height'] !== '' ? $row['height'] : null,
                            'bar_dia' => $row['bar_dia'] ?: null,
                            'bar_length' => $row['bar_length'] ?: null,
                            'no_of_bar' => $row['no_of_bar'] ?: null,
                            'source' => 'ai_drawing',
                            'source_file' => $cached['file_name'] ?? null,
                        ],
                    ]);
                    $itemCount++;
                }
            }

            if (!$takeoff->ref_drawing && !empty($cached['file_name'])) {
                $takeoff->update(['ref_drawing' => mb_substr($cached['file_name'], 0, 255)]);
            }
        });

        Cache::forget($this->cacheKey($takeoff, $token));

        return redirect()->route('takeoff.show', $takeoff)
            ->with('success', "AI takeoff imported: {$sectionCount} section(s), {$itemCount} item(s). Please check the quantities against the drawing.");
    }

    private function cacheKey(TakeoffSheet $takeoff, string $token): string
    {
        return 'ai_takeoff:' . $takeoff->id . ':' . auth()->id() . ':' . $token;
    }

    private function checkEditPermission(TakeoffSheet $takeoff): void
    {
        $userId = auth()->id();
        if ($userId === $takeoff->created_by) {
            return;
        }

        $approved = TakeoffEditRequest::where('takeoff_sheet_id', $takeoff->id)
            ->where('user_id', $userId)
            ->where('status', 'approved')
            ->exists();

        if (!$approved) {
            abort(403, 'You do not have permission to edit this takeoff sheet. Please request access from the creator.');
        }
    }
}
