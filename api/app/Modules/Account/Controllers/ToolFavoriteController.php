<?php

namespace App\Modules\Account\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Account\Models\ToolFavorite;
use Illuminate\Http\Request;

/**
 * Starred tools. Every query is scoped to the caller; PUT and DELETE are
 * idempotent, so a double click or a retry never errors.
 */
class ToolFavoriteController extends Controller
{
    public function index(Request $request)
    {
        $rows = ToolFavorite::where('user_id', $request->user()->id)
            ->latest()
            ->get(['tool_slug', 'created_at'])
            ->map(fn ($row) => ['slug' => $row->tool_slug, 'saved_at' => $row->created_at]);

        return response()->json(['data' => $rows->values()]);
    }

    public function store(Request $request, string $slug)
    {
        ToolFavorite::firstOrCreate(['user_id' => $request->user()->id, 'tool_slug' => $slug]);

        return response()->json(['saved' => true]);
    }

    public function destroy(Request $request, string $slug)
    {
        ToolFavorite::where('user_id', $request->user()->id)->where('tool_slug', $slug)->delete();

        return response()->json(['saved' => false]);
    }
}
