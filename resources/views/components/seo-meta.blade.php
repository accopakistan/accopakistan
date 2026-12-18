<title>{{ $metaTitle }}</title>
<meta name="description" content="{{ $metaDescription }}">
@if ($metaKeywords)
    <meta name="keywords" content="{{ $metaKeywords }}">
@endif
<link rel="canonical" href="{{ $canonicalUrl }}">
<meta name="robots" content="{{ $robots }}">

<meta property="og:site_name" content="{{ \App\Models\Setting::get('site_name', config('app.name')) }}">
<meta property="og:title" content="{{ $metaTitle }}">
<meta property="og:description" content="{{ $metaDescription }}">
<meta property="og:url" content="{{ $canonicalUrl }}">
<meta property="og:type" content="{{ $isArticle ? 'article' : 'website' }}">
<meta property="og:locale" content="en_PK">
@if ($isArticle && $seoable->published_at)
    <meta property="article:published_time" content="{{ $seoable->published_at->toIso8601String() }}">
    <meta property="article:modified_time" content="{{ $seoable->updated_at->toIso8601String() }}">
@endif
@if ($ogImage)
    <meta property="og:image" content="{{ $ogImage }}">
    <meta property="og:image:alt" content="{{ $metaTitle }}">
@endif

<meta name="twitter:card" content="{{ $seoable?->seo?->twitter_card ?? 'summary_large_image' }}">
<meta name="twitter:title" content="{{ $metaTitle }}">
<meta name="twitter:description" content="{{ $metaDescription }}">
@if ($ogImage)
    <meta name="twitter:image" content="{{ $ogImage }}">
@endif

@if ($schemaJson)
    <script type="application/ld+json">{!! \App\Support\Schema::json($schemaJson) !!}</script>
@endif
