<?php

namespace App\Services;

use App\Models\Company;
use App\Models\File;
use App\Models\Place;
use Throwable;

/**
 * Builds a company logo as ESC/POS raster (GS v 0) for thermal tickets.
 */
class EscPosLogoService
{
    /** Max printable width in dots for ~80mm (leave side margins). */
    private const MAX_WIDTH_DOTS = 384;

    /**
     * @return array{
     *   company_name: ?string,
     *   company_document_type: ?string,
     *   company_document_number: ?string,
     *   company_address: ?string,
     *   company_phone: ?string,
     *   company_email: ?string,
     *   place_name: ?string,
     *   place_address: ?string,
     *   place_phone: ?string,
     *   place_email: ?string,
     *   logo_raster_base64: ?string
     * }
     */
    public function brandForPlaceId(?int $placeId): array
    {
        $empty = [
            'company_name' => null,
            'company_document_type' => null,
            'company_document_number' => null,
            'company_address' => null,
            'company_phone' => null,
            'company_email' => null,
            'place_name' => null,
            'place_address' => null,
            'place_phone' => null,
            'place_email' => null,
            'logo_raster_base64' => null,
        ];

        if (! $placeId) {
            return $empty;
        }

        $place = Place::query()->with('company')->find($placeId);
        $company = $place?->company;

        return [
            'company_name' => $company?->name,
            'company_document_type' => $company?->document_type,
            'company_document_number' => $company?->document_number,
            'company_address' => $company?->address,
            'company_phone' => $company?->phone,
            'company_email' => $company?->email,
            'place_name' => $place?->name,
            'place_address' => $place?->address,
            'place_phone' => $place?->phone,
            'place_email' => $place?->email,
            'logo_raster_base64' => $company ? $this->rasterBase64ForCompany($company) : null,
        ];
    }

    public function rasterBase64ForCompany(Company $company): ?string
    {
        if (! extension_loaded('gd')) {
            return null;
        }

        try {
            $bytes = $this->readLogoBytes($company);
            if ($bytes === null || $bytes === '') {
                return null;
            }

            $raster = $this->imageBytesToEscPosRaster($bytes);
            if ($raster === null || $raster === '') {
                return null;
            }

            return base64_encode($raster);
        } catch (Throwable) {
            return null;
        }
    }

    protected function readLogoBytes(Company $company): ?string
    {
        $file = File::query()
            ->where('model_name', 'companies')
            ->where(function ($query) use ($company) {
                $query->where('model_id', $company->id)
                    ->orWhere('model_id', (string) $company->id);
            })
            ->where('name', 'PHOTO_LOGO')
            ->where(function ($query) {
                $query->whereNull('status')
                    ->orWhere('status', '')
                    ->orWhereNotIn('status', ['eliminado', 'deleted', 'inactive']);
            })
            ->latest('id')
            ->first();

        if (! $file || ! $file->url) {
            return null;
        }

        $relative = ltrim(str_replace('\\', '/', (string) $file->url), '/');
        $candidates = [
            storage_path('app/public/'.$relative),
            storage_path('app/'.$relative),
        ];

        // DB url is often "companies/{id}/file.ext" while disk root is already .../companies
        if (str_starts_with($relative, 'companies/')) {
            $underDisk = substr($relative, strlen('companies/'));
            $candidates[] = storage_path('app/public/companies/'.$underDisk);
        }

        foreach ($candidates as $path) {
            if (is_string($path) && is_file($path) && is_readable($path)) {
                $contents = @file_get_contents($path);
                if ($contents !== false && $contents !== '') {
                    return $contents;
                }
            }
        }

        $url = $file->full_url;
        if (is_string($url) && str_starts_with($url, 'http')) {
            $contents = @file_get_contents($url);
            if ($contents !== false && $contents !== '') {
                return $contents;
            }
        }

        return null;
    }

    protected function imageBytesToEscPosRaster(string $bytes): ?string
    {
        $src = @imagecreatefromstring($bytes);
        if ($src === false) {
            return null;
        }

        $srcW = imagesx($src);
        $srcH = imagesy($src);
        if ($srcW < 1 || $srcH < 1) {
            imagedestroy($src);

            return null;
        }

        $targetW = min(self::MAX_WIDTH_DOTS, $srcW);
        // Width must be multiple of 8 for clean packing
        $targetW = max(8, (int) (floor($targetW / 8) * 8));
        $targetH = max(1, (int) round($srcH * ($targetW / $srcW)));

        $dst = imagecreatetruecolor($targetW, $targetH);
        if ($dst === false) {
            imagedestroy($src);

            return null;
        }

        $white = imagecolorallocate($dst, 255, 255, 255);
        imagefilledrectangle($dst, 0, 0, $targetW, $targetH, $white);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $targetW, $targetH, $srcW, $srcH);
        imagedestroy($src);

        $widthBytes = (int) ($targetW / 8);
        $body = '';
        for ($y = 0; $y < $targetH; $y++) {
            for ($bx = 0; $bx < $widthBytes; $bx++) {
                $byte = 0;
                for ($bit = 0; $bit < 8; $bit++) {
                    $x = $bx * 8 + $bit;
                    $rgb = imagecolorat($dst, $x, $y);
                    $r = ($rgb >> 16) & 0xFF;
                    $g = ($rgb >> 8) & 0xFF;
                    $b = $rgb & 0xFF;
                    $grey = (int) (($r + $g + $b) / 3);
                    // Dark pixels print as black (1)
                    if ($grey < 180) {
                        $byte |= 0x80 >> $bit;
                    }
                }
                $body .= chr($byte);
            }
        }
        imagedestroy($dst);

        // GS v 0 m xL xH yL yH data
        $header = "\x1d\x76\x30\x00"
            .chr($widthBytes & 0xFF).chr(($widthBytes >> 8) & 0xFF)
            .chr($targetH & 0xFF).chr(($targetH >> 8) & 0xFF);

        return $header.$body;
    }
}
