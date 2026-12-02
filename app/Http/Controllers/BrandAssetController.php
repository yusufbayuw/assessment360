<?php

namespace App\Http\Controllers;

use App\Models\ApplicationSetting;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BrandAssetController
{
    public function __invoke(string $asset): StreamedResponse
    {
        $settings = ApplicationSetting::current();
        $path = match ($asset) {
            'logo' => $settings->logo_path,
            'favicon' => $settings->favicon_path,
            default => null,
        };

        abort_unless(is_string($path) && preg_match('~^branding/[a-z0-9_-]+\.(png|jpe?g|webp)$~iD', $path), 404);
        $disk = Storage::disk('local');
        abort_unless($disk->exists($path), 404);

        return $disk->response($path, headers: ['X-Content-Type-Options' => 'nosniff']);
    }
}
