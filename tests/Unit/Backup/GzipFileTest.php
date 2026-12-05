<?php

use App\Backup\GzipFile;

/*
 * A backup is trusted only once it reads back whole (MM-10 review): a gzip cut short
 * by a full disk must never be renamed into place.
 */

beforeEach(function () {
    $this->path = tempnam(sys_get_temp_dir(), 'milly-gzip-test-');
    $this->sql = str_repeat("INSERT INTO `settings` VALUES (1,'time_zone','\"America/Toronto\"');\n", 20000)."-- Dump completed on 2026-01-11\n";
    file_put_contents($this->path, gzencode($this->sql, 6));
});

afterEach(fn () => @unlink($this->path));

it('accepts a gzip that reads back as every byte written into it', function () {
    expect(GzipFile::readsBackAs($this->path, strlen($this->sql)))->toBeTrue();
});

it('refuses a gzip cut short, as a full disk leaves it', function () {
    $whole = file_get_contents($this->path);
    file_put_contents($this->path, substr($whole, 0, (int) (strlen($whole) * 0.6)));

    expect(GzipFile::readsBackAs($this->path, strlen($this->sql)))->toBeFalse();
});

it('refuses a gzip missing only its last few bytes', function () {
    $whole = file_get_contents($this->path);
    file_put_contents($this->path, substr($whole, 0, -4));

    expect(GzipFile::readsBackAs($this->path, strlen($this->sql)))->toBeFalse();
});

it('refuses a file that is not a gzip at all, or reads back a different length', function () {
    expect(GzipFile::readsBackAs($this->path, strlen($this->sql) + 1))->toBeFalse();

    file_put_contents($this->path, '');

    expect(GzipFile::readsBackAs($this->path, strlen($this->sql)))->toBeFalse();
});
