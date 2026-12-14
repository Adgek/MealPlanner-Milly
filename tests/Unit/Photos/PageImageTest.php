<?php

use App\Photos\PageImage;

/*
 * Finding the dish's picture on a recipe page (MM-35), so pasting the page's
 * address is enough. Plain HTML strings; no network.
 */

it('finds the picture a recipe page names for link previews', function () {
    $html = <<<'HTML'
        <!doctype html><html><head>
        <title>Beef Bulgogi</title>
        <meta property="og:title" content="Beef Bulgogi">
        <meta property="og:image" content="https://cdn.example.com/bulgogi-1200.jpg">
        </head><body><img src="/logo.png"></body></html>
        HTML;

    expect(PageImage::find($html, 'https://recipes.example.com/bulgogi'))
        ->toBe('https://cdn.example.com/bulgogi-1200.jpg');
});

it('prefers the secure Open Graph address, then og:image, then the Twitter card, then image_src', function () {
    $all = '<meta name="twitter:image" content="https://x.example/t.jpg">'
        .'<link rel="image_src" href="https://x.example/s.jpg">'
        .'<meta property="og:image" content="http://x.example/o.jpg">'
        .'<meta property="og:image:secure_url" content="https://x.example/o-secure.jpg">';

    expect(PageImage::find("<head>{$all}</head>", 'https://x.example/'))->toBe('https://x.example/o-secure.jpg')
        ->and(PageImage::find('<head><meta name="twitter:image" content="https://x.example/t.jpg"><link rel="image_src" href="https://x.example/s.jpg"></head>', 'https://x.example/'))
        ->toBe('https://x.example/t.jpg')
        ->and(PageImage::find('<head><link rel="image_src" href="https://x.example/s.jpg"></head>', 'https://x.example/'))
        ->toBe('https://x.example/s.jpg');
});

it('makes a relative address absolute against the page', function () {
    $page = 'https://recipes.example.com/korean/bulgogi.html';

    expect(PageImage::resolve('/img/bulgogi.jpg', $page))->toBe('https://recipes.example.com/img/bulgogi.jpg')
        ->and(PageImage::resolve('img/bulgogi.jpg', $page))->toBe('https://recipes.example.com/korean/img/bulgogi.jpg')
        ->and(PageImage::resolve('//cdn.example.com/b.jpg', $page))->toBe('https://cdn.example.com/b.jpg')
        ->and(PageImage::resolve('/b.jpg', 'http://nas.local:8080/r'))->toBe('http://nas.local:8080/b.jpg');
});

it('decodes the entities a page writes in an address', function () {
    expect(PageImage::find('<meta property="og:image" content="https://x.example/i.jpg?w=1200&amp;h=800">', 'https://x.example/'))
        ->toBe('https://x.example/i.jpg?w=1200&h=800');
});

it('says there is none when the page names no picture, or only one that is not on the web', function () {
    expect(PageImage::find('<html><head><title>No picture</title></head><body><img src="a.jpg"></body></html>', 'https://x.example/'))->toBeNull()
        ->and(PageImage::find('', 'https://x.example/'))->toBeNull()
        ->and(PageImage::find('<meta property="og:image" content="data:image/png;base64,AAAA">', 'https://x.example/'))->toBeNull()
        ->and(PageImage::find('<meta property="og:image" content="file:///etc/passwd">', 'https://x.example/'))->toBeNull();
});

it('takes only http and https as a web address', function () {
    expect(PageImage::isWebAddress('https://x.example/a.jpg'))->toBeTrue()
        ->and(PageImage::isWebAddress('http://x.example'))->toBeTrue()
        ->and(PageImage::isWebAddress('ftp://x.example/a.jpg'))->toBeFalse()
        ->and(PageImage::isWebAddress('www.example.com/a.jpg'))->toBeFalse()
        ->and(PageImage::isWebAddress('https://'))->toBeFalse();
});
