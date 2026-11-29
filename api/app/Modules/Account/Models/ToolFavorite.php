<?php

namespace App\Modules\Account\Models;

use Illuminate\Database\Eloquent\Model;

class ToolFavorite extends Model
{
    protected $table = 'tool_favorites';

    protected $fillable = ['user_id', 'tool_slug'];

    /**
     * Every tool on the site, by slug. Must match TOOL_GROUPS in
     * sydev-front/src/page/site/tools/toolStyles.js (its path without the
     * leading slash; the two converters keep their "convert/" prefix out).
     */
    public const SLUGS = [
        'token-calculator', 'agents-md', 'tool-schema', 'prompt-library', 'jsonl-validator', 'arabic-text',
        'json-toolkit', 'text-diff', 'jwt-decoder', 'cron-builder', 'mock-data',
        'svg-toolkit', 'favicon-generator', 'og-image', 'code-image', 'playground', 'components',
        'image-compressor', 'jpg-to-png', 'png-to-webp', 'qr-code-generator', 'spin-wheel',
    ];
}
