<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Tenant;
use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class TenantLogoService
{
    private const MAX_DIMENSION = 600;

    /**
     * Optimize, resize (preserving transparency), store, and assign a new logo for the tenant.
     */
    public function uploadLogo(Tenant $tenant, UploadedFile $file): Tenant
    {
        if (!extension_loaded('gd')) {
            throw new RuntimeException('La extensión PHP GD no está disponible en el servidor.');
        }

        $realPath = $file->getRealPath();
        if ($realPath === false || !is_file($realPath)) {
            throw new RuntimeException('No se pudo leer el archivo de imagen subido.');
        }

        $imageInfo = @getimagesize($realPath);
        if ($imageInfo === false) {
            throw new RuntimeException('El archivo no es una imagen válida.');
        }

        [$srcWidth, $srcHeight] = $imageInfo;
        $mime = (string) ($imageInfo['mime'] ?? '');

        $srcImage = $this->createImageFromFile($realPath, $mime);
        $isJpeg = $mime === 'image/jpeg';

        [$targetWidth, $targetHeight] = $this->calculateTargetDimensions($srcWidth, $srcHeight);

        $dstImage = imagecreatetruecolor($targetWidth, $targetHeight);
        if ($dstImage === false) {
            imagedestroy($srcImage);
            throw new RuntimeException('No se pudo procesar el lienzo de la imagen.');
        }

        if ($isJpeg) {
            $white = imagecolorallocate($dstImage, 255, 255, 255);
            if ($white !== false) {
                imagefill($dstImage, 0, 0, $white);
            }
        } else {
            imagealphablending($dstImage, false);
            imagesavealpha($dstImage, true);
            $transparent = imagecolorallocatealpha($dstImage, 0, 0, 0, 127);
            if ($transparent !== false) {
                imagefill($dstImage, 0, 0, $transparent);
            }
        }

        imagecopyresampled(
            $dstImage,
            $srcImage,
            0,
            0,
            0,
            0,
            $targetWidth,
            $targetHeight,
            $srcWidth,
            $srcHeight
        );

        $binary = $this->encodeImage($dstImage, $isJpeg);

        imagedestroy($srcImage);
        imagedestroy($dstImage);

        $extension = $isJpeg ? 'jpg' : 'png';
        $timestamp = now()->timestamp;
        $relativePath = "tenants/{$tenant->id}/branding/logo_{$timestamp}.{$extension}";

        $disk = Storage::disk('public');
        if (!$disk->put($relativePath, $binary)) {
            throw new RuntimeException('No se pudo guardar el logo en el almacenamiento público.');
        }

        $previousPath = $tenant->logo_path;

        $tenant->forceFill([
            'logo_path' => $relativePath,
            'logo_updated_at' => now(),
        ])->save();

        if (!empty($previousPath) && $previousPath !== $relativePath && $disk->exists($previousPath)) {
            $disk->delete($previousPath);
        }

        return $tenant->fresh() ?? $tenant;
    }

    /**
     * Delete the current tenant logo from disk and clear database fields.
     */
    public function deleteLogo(Tenant $tenant): void
    {
        $disk = Storage::disk('public');
        $previousPath = $tenant->logo_path;

        if (!empty($previousPath) && $disk->exists($previousPath)) {
            $disk->delete($previousPath);
        }

        $tenant->forceFill([
            'logo_path' => null,
            'logo_updated_at' => null,
        ])->save();
    }

    /**
     * Create a GD image resource from a PNG, JPEG, or WebP file.
     */
    private function createImageFromFile(string $path, string $mime): GdImage
    {
        $image = match ($mime) {
            'image/png' => @imagecreatefrompng($path),
            'image/jpeg' => @imagecreatefromjpeg($path),
            'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false,
            default => false,
        };

        if (!$image instanceof GdImage) {
            throw new RuntimeException('Formato de imagen no soportado. Usa PNG, JPG o WebP.');
        }

        return $image;
    }

    /**
     * Proportionally scale down dimensions exceeding MAX_DIMENSION without upscaling smaller images.
     *
     * @return array{0: int, 1: int}
     */
    private function calculateTargetDimensions(int $width, int $height): array
    {
        if ($width <= 0 || $height <= 0) {
            throw new RuntimeException('Las dimensiones de la imagen no son válidas.');
        }

        if ($width <= self::MAX_DIMENSION && $height <= self::MAX_DIMENSION) {
            return [$width, $height];
        }

        $ratio = min(self::MAX_DIMENSION / $width, self::MAX_DIMENSION / $height);

        return [
            max(1, (int) round($width * $ratio)),
            max(1, (int) round($height * $ratio)),
        ];
    }

    /**
     * Encode a GD image to PNG or JPEG binary string.
     */
    private function encodeImage(GdImage $image, bool $asJpeg): string
    {
        ob_start();
        $ok = $asJpeg
            ? imagejpeg($image, null, 88)
            : imagepng($image, null, 6);
        $binary = ob_get_clean();

        if (!$ok || !is_string($binary) || $binary === '') {
            throw new RuntimeException('Error al codificar la imagen optimizada.');
        }

        return $binary;
    }
}
