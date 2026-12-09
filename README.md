# PHL 3.0 — Esnek, Sıfır Bağımlılıklı PHP Şablon Motoru (`.phl`)

PHL, tek bir PHP dosyasından (`Phl.php`) oluşan, sıfır bağımlılıklı, saf PHP'ye derlenen modern bir şablon motorudur.

## Temel Felsefe

PHL geliştiricinin proje yapısına karışmaz. `app/`, `views/`, `pages/`, `layouts/`, `components/` gibi **hiçbir klasörü zorunlu kılmaz**. İstediğiniz isimle, istediğiniz derinlikte klasör oluşturup PHL'ye tanıtabilirsiniz.

## Kurulum

Sadece `Phl.php` dosyasını projenize kopyalayın (veya Composer ile `phl/engine` olarak ekleyin):

```php
require_once 'Phl.php';
```

## Kullanım Senaryoları

```php
// Tek klasör
Phl::init(__DIR__ . '/templates');
echo phl('home', ['title' => 'Merhaba']);

// Birden fazla klasör
Phl::init([__DIR__ . '/frontend', __DIR__ . '/backend', __DIR__ . '/shared']);

// Namespace kullanımı
$phl = Phl::init()
    ->addPath(__DIR__ . '/admin-area', 'admin')
    ->addPath(__DIR__ . '/design-library', 'design');
echo phl('@admin/dashboard');

// Doğrudan dosya (hiç klasör tanımlamadan)
echo Phl::file(__DIR__ . '/anything/my-template.phl', ['name' => 'Kerem']);
```

## Desteklenen Direktifler

- **Koşullar:** `@if`, `@elseif`, `@else`, `@endif`, `@unless`, `@endunless`, `@isset`, `@endisset`, `@empty($var) ... @endempty`, `@switch`, `@case`, `@default`, `@endswitch`
- **Döngüler:** `@for(item in items)`, `@for(key, val in items)`, `@forelse(...)`, `@empty` (boş döngü), `@endfor`, `@endforelse`, `@break`, `@continue` (`loop.index`, `loop.index0`, `loop.first`, `loop.last`, `loop.count` iç içe döngülerde otomatik korunur)
- **Kalıtım & Yerleşim:** `@extends`, `@block`, `@endblock`, `@yield`, `@parent`, `@include`
- **Bileşen & Slot:** `<phl:buton>`, `<phl:@design/buton :disabled="isDisabled">`, `<phl:slot name="header">`, `<slot />`, `<slot name="header" />`, `@props(['title' => 'Varsayılan', 'id:int'])`
- **Yardımcılar:** `@stack`, `@push`, `@endpush`, `@once`, `@endonce`, `@csrf`, `@debug($var)`, `@phlStyles`, `@php ... @endphp`

## Filtreler

`upper`, `lower`, `title`, `capitalize`, `trim`, `length`, `number`, `tl`, `currency`, `default`, `truncate`, `date`, `nl2br`, `json`, `escape` (`e`), `raw`, `slug`, `first`, `last`, `join`, `replace`, `filesize` ve özel `$phl->filter('isim', fn)` tanımlama.

## Güvenlik

- **Varsayılan HTML Escaping:** `{{ expr }}` tüm çıktıları `ENT_QUOTES | ENT_SUBSTITUTE` ile kaçışlar; ham çıktı için `{!! expr !!}` veya `{{ expr|raw }}` gerekir.
- **Güvenli Expression Parser:** Rastgele PHP fonksiyonu ve nesne metot çağrıları (`->`, `::`, backtick) engellenir; yalnızca izinli güvenli fonksiyonlar (`count`, `empty`, `isset`, `in_array`, `min`, `max`, `hasSlot` vb.) çalışır.
- **Safe Mode:** Güvenilmeyen kullanıcı şablonları için `safeMode: true` (`$phl->setSafeMode(true)`) açıldığında `@php ... @endphp` direktifi derleme aşamasında engellenir. (`@php` yalnızca geliştiricinin kendi yazdığı güvenilir şablonlar içindir.)
- **Path Traversal Koruması:** `..` ve kayıtlı klasör dışına çıkan yollar `realpath()` doğrulamasıyla engellenir.
- **Production Hata Modu:** `debug: false` ayarlandığında son kullanıcıya hassas PHP dosya yolları ve hata detayları gösterilmez.

## Performans ve Cache

- **SHA-256 Anahtar & Sürüm Takibi:** Cache anahtarı `Phl::VERSION`, `PHP_VERSION_ID`, `safeMode` ve dosya yolunun SHA-256 özetidir.
- **Bağımlılık Takibi:** `@extends`, `@include` ve `<phl:...>` bileşen bağımlılıkları derlenmiş dosya üst bilgisinde saklanır; alt dosyalardan biri değiştiğinde ana şablon önbelleği otomatik yenilenir.
- **Atomik Yazım:** Geçici dosyaya yazılıp `rename()` ile taşınır; eşzamanlı isteklerde yarım dosya okunmaz.
- **Tam Kontrol:** Varsayılan cache `sys_get_temp_dir()/phl_cache` altındadır (proje klasörünü kirletmez). Özel klasör verilebilir veya `cacheDir: false` ile devre dışı bırakılabilir. `$phl->clearCache()` ile manuel temizlenir.

## PHL 2.0 → 3.0 Uyumluluk Notları

- `Phl::init()`, `phl()`, `@extends`, `@block`, `@yield`, `@if`, `@for`, `<phl:...>` ve tüm 2.0 filtreleri korunmuştur.
- **Önemli Değişiklikler:**
  - `components/` klasörü için gizli fallback kaldırıldı; bileşenler artık yalnızca kayıtlı `paths` ve `@namespace` üzerinden çözülür.
  - Güvenlik nedeniyle şablon ifadelerinde doğrudan metot çağrısı (`obj.method()` veya `->`) ve whitelist dışı PHP fonksiyonları artık `PhlException` fırlatır.
