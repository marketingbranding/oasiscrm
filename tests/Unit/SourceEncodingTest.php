<?php

namespace Tests\Unit;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class SourceEncodingTest extends TestCase
{
    /**
     * Mojibake markers are written as byte sequences so this test file never
     * contains the corrupted text it guards against.
     *
     * @return array<string, string>
     */
    private function mojibakeMarkers(): array
    {
        return [
            'euro-prefix (a-circumflex + euro)' => "\xC3\xA2\xE2\x82\xAC",
            'middle-dot (A-circumflex + middle dot)' => "\xC3\x82\xC2\xB7",
            'A-tilde' => "\xC3\x83",
            'A-circumflex (latin-1 mojibake)' => "\xC3\x82",
            'fullwidth-plus' => "\xC3\xAF\xC2\xBC",
            'check-mark' => "\xC3\xA2\xC5\x93",
        ];
    }

    /**
     * @return array<int, string>
     */
    private function sourceFiles(): array
    {
        $files = [];
        $base = dirname(__DIR__, 2);

        foreach ([$base.DIRECTORY_SEPARATOR.'resources', $base.DIRECTORY_SEPARATOR.'app'] as $root) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
            );

            foreach ($iterator as $file) {
                if (! $file->isFile()) {
                    continue;
                }

                if (! in_array(strtolower($file->getExtension()), ['php', 'js', 'css', 'json'], true)) {
                    continue;
                }

                $files[] = $file->getPathname();
            }
        }

        return $files;
    }

    public function test_resources_and_app_sources_are_utf8_without_mojibake(): void
    {
        $markers = $this->mojibakeMarkers();
        $violations = [];
        $base = dirname(__DIR__, 2).DIRECTORY_SEPARATOR;

        foreach ($this->sourceFiles() as $path) {
            $content = file_get_contents($path);
            $relative = str_replace($base, '', $path);

            if (str_starts_with($content, "\xEF\xBB\xBF")) {
                $violations[] = $relative.': starts with a UTF-8 BOM';
            }

            if (! mb_check_encoding($content, 'UTF-8')) {
                $violations[] = $relative.': is not valid UTF-8';
            }

            foreach ($markers as $label => $needle) {
                $count = substr_count($content, $needle);

                if ($count > 0) {
                    $violations[] = $relative.': '.$label.' x'.$count;
                }
            }
        }

        $this->assertSame([], $violations, implode("\n", $violations));
    }
}
