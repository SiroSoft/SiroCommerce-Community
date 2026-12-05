<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Support\ImageDerivativeService;
use PHPUnit\Framework\TestCase;
use Siro\Core\Storage;

final class ImageDerivativeServiceGapTest extends TestCase
{
    /** @var array<int, string> */
    private array $tempFiles = [];

    /** @var array<int, string> */
    private array $tempDirs = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake();
    }

    protected function tearDown(): void
    {
        Storage::reset();
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) @unlink($file);
        }
        foreach ($this->tempDirs as $dir) {
            if (is_dir($dir)) @rmdir($dir);
        }
        parent::tearDown();
    }

    public function testMissingSourceReturnsNull(): void
    {
        self::assertNull((new ImageDerivativeService())->generate('/nonexistent/siro-missing.png', 'uploads/original.png'));
    }

    public function testUnsupportedTypeReturnsNull(): void
    {
        $image = imagecreatetruecolor(40, 30);
        self::assertInstanceOf(\GdImage::class, $image);
        $path = sys_get_temp_dir() . '/siro-derivative-' . bin2hex(random_bytes(8)) . '.gif';
        self::assertTrue(imagegif($image, $path));
        imagedestroy($image);
        $this->tempFiles[] = $path;

        self::assertSame(IMAGETYPE_GIF, getimagesize($path)[2]);
        self::assertNull((new ImageDerivativeService())->generate($path, 'uploads/original.gif'));
    }

    public function testZeroDimensionHeaderReturnsNull(): void
    {
        $path = $this->pngHeaderOnly(0, 80);
        $info = getimagesize($path);
        self::assertIsArray($info);
        self::assertSame(0, $info[0]);
        self::assertNull((new ImageDerivativeService())->generate($path, 'uploads/original.png'));
    }

    public function testTruncatedPngFailsToLoad(): void
    {
        // Valid IHDR (getimagesize succeeds) but no IDAT, so GD cannot load it.
        $path = $this->pngHeaderOnly(100, 80);
        self::assertFalse(@imagecreatefrompng($path));
        self::assertNull((new ImageDerivativeService())->generate($path, 'uploads/original.png'));
    }

    public function testJpegSourceLoads(): void
    {
        $image = imagecreatetruecolor(200, 100);
        self::assertInstanceOf(\GdImage::class, $image);
        $fill = imagecolorallocate($image, 200, 40, 40);
        self::assertIsInt($fill);
        imagefilledrectangle($image, 0, 0, 200, 100, $fill);
        $path = sys_get_temp_dir() . '/siro-derivative-' . bin2hex(random_bytes(8)) . '.jpg';
        self::assertTrue(imagejpeg($image, $path));
        imagedestroy($image);
        $this->tempFiles[] = $path;

        $result = (new ImageDerivativeService())->generate($path, 'uploads/photo.jpg');
        self::assertNotNull($result);
        self::assertSame([320, 640, 960], array_column($result['variants'], 'w'));
    }

    public function testWebpSourceLoads(): void
    {
        $image = imagecreatetruecolor(200, 100);
        self::assertInstanceOf(\GdImage::class, $image);
        $fill = imagecolorallocate($image, 40, 200, 40);
        self::assertIsInt($fill);
        imagefilledrectangle($image, 0, 0, 200, 100, $fill);
        $path = sys_get_temp_dir() . '/siro-derivative-' . bin2hex(random_bytes(8)) . '.webp';
        self::assertTrue(imagewebp($image, $path));
        imagedestroy($image);
        $this->tempFiles[] = $path;

        $result = (new ImageDerivativeService())->generate($path, 'uploads/photo.webp');
        self::assertNotNull($result);
        self::assertSame([320, 640, 960], array_column($result['variants'], 'w'));
    }

    public function testOversizedImageIsBoundedToMaxDimension(): void
    {
        $image = imagecreatetruecolor(3000, 1500);
        self::assertInstanceOf(\GdImage::class, $image);
        $fill = imagecolorallocate($image, 40, 120, 200);
        self::assertIsInt($fill);
        imagefilledrectangle($image, 0, 0, 3000, 1500, $fill);
        $path = sys_get_temp_dir() . '/siro-derivative-' . bin2hex(random_bytes(8)) . '.png';
        self::assertTrue(imagepng($image, $path));
        imagedestroy($image);
        $this->tempFiles[] = $path;

        $result = (new ImageDerivativeService())->generate($path, 'uploads/huge.png');
        self::assertNotNull($result);
        // Bounded to 2000x1000, so the 320 rendition is 320x160.
        self::assertSame([320, 640, 960], array_column($result['variants'], 'w'));
        $bytes = Storage::get('uploads/' . hash_file('sha256', $path) . '_320.webp');
        self::assertNotNull($bytes);
        $info = getimagesizefromstring($bytes);
        self::assertIsArray($info);
        self::assertSame(320, $info[0]);
        self::assertSame(160, $info[1]);
    }

    public function testStoragePutFailureReturnsNull(): void
    {
        Storage::reset();
        try {
            $image = imagecreatetruecolor(200, 100);
            self::assertInstanceOf(\GdImage::class, $image);
            $fill = imagecolorallocate($image, 40, 120, 200);
            self::assertIsInt($fill);
            imagefilledrectangle($image, 0, 0, 200, 100, $fill);
            $path = sys_get_temp_dir() . '/siro-derivative-' . bin2hex(random_bytes(8)) . '.png';
            self::assertTrue(imagepng($image, $path));
            imagedestroy($image);
            $this->tempFiles[] = $path;

            $hash = (string) hash_file('sha256', $path);
            // A directory where the 320 WebP must go makes the real
            // Storage::put fail (file_put_contents on a directory).
            $blockingDir = Storage::localPath('gap-put-fail/' . $hash . '_320.webp');
            mkdir($blockingDir, 0777, true);
            $this->tempDirs[] = $blockingDir;
            $this->tempDirs[] = dirname($blockingDir);

            self::assertNull((new ImageDerivativeService())->generate($path, 'gap-put-fail/original.png'));
        } finally {
            Storage::fake();
        }
    }

    public function testSupportsAvifMatchesActualEncodeCapability(): void
    {
        // Capability flags lie on some GD builds (imageavif exists and
        // IMG_AVIF is set, yet encoding is disabled and yields no bytes),
        // so supportsAvif() must agree with a real probe encode.
        $probe = imagecreatetruecolor(2, 2);
        self::assertInstanceOf(\GdImage::class, $probe);
        try {
            ob_start();
            $ok = function_exists('imageavif') && @imageavif($probe, null, ImageDerivativeService::AVIF_QUALITY);
            $bytes = ob_get_clean();
        } finally {
            imagedestroy($probe);
        }
        self::assertSame($ok && is_string($bytes) && $bytes !== '', ImageDerivativeService::supportsAvif());
    }

    public function testLoadReturnsNullForUnknownImageType(): void
    {
        $image = imagecreatetruecolor(10, 10);
        self::assertInstanceOf(\GdImage::class, $image);
        $path = sys_get_temp_dir() . '/siro-derivative-' . bin2hex(random_bytes(8)) . '.png';
        self::assertTrue(imagepng($image, $path));
        imagedestroy($image);
        $this->tempFiles[] = $path;

        $load = new \ReflectionMethod(ImageDerivativeService::class, 'load');
        $load->setAccessible(true);
        self::assertNull($load->invoke(new ImageDerivativeService(), $path, 999));
    }

    public function testResizeRejectsNonPositiveDimensions(): void
    {
        $image = imagecreatetruecolor(10, 10);
        self::assertInstanceOf(\GdImage::class, $image);
        $resize = new \ReflectionMethod(ImageDerivativeService::class, 'resize');
        $resize->setAccessible(true);
        try {
            self::assertNull($resize->invoke(new ImageDerivativeService(), $image, 0, 10));
            self::assertNull($resize->invoke(new ImageDerivativeService(), $image, 10, 0));
        } finally {
            imagedestroy($image);
        }
    }

    public function testEncodeAvifMatchesEncodeCapability(): void
    {
        $image = imagecreatetruecolor(10, 10);
        self::assertInstanceOf(\GdImage::class, $image);
        $encode = new \ReflectionMethod(ImageDerivativeService::class, 'encode');
        $encode->setAccessible(true);
        try {
            $bytes = $encode->invoke(new ImageDerivativeService(), $image, ImageDerivativeService::FORMAT_AVIF);
            if (ImageDerivativeService::supportsAvif()) {
                self::assertIsString($bytes);
                $info = getimagesizefromstring($bytes);
                self::assertIsArray($info);
                self::assertSame(IMAGETYPE_AVIF, $info[2]);
            } else {
                self::assertNull($bytes);
            }
        } finally {
            imagedestroy($image);
        }
    }

    /**
     * A PNG with a valid signature + IHDR and no image data: getimagesize
     * reads the dimensions from IHDR, but GD cannot decode the file.
     */
    private function pngHeaderOnly(int $width, int $height): string
    {
        $data = pack('N', $width) . pack('N', $height) . chr(8) . chr(2) . chr(0) . chr(0) . chr(0);
        $chunk = pack('N', 13) . 'IHDR' . $data . pack('N', crc32('IHDR' . $data));
        $path = sys_get_temp_dir() . '/siro-derivative-' . bin2hex(random_bytes(8)) . '.png';
        file_put_contents($path, "\x89PNG\r\n\x1a\n" . $chunk);
        $this->tempFiles[] = $path;
        return $path;
    }
}
