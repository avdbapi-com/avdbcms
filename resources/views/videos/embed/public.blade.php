@use(App\Models\Video)

@php
    $locale = str_replace('_', '-', (string) app()->getLocale());
    $languageConfig = (array) config('languages.' . app()->getLocale(), []);
    $baseLocale = strtolower((string) explode('-', $locale)[0]);
    $isRtl = array_key_exists('rtl', $languageConfig)
        ? (bool) $languageConfig['rtl']
        : in_array($baseLocale, ['ar', 'fa', 'he', 'ur'], true);
@endphp
<!DOCTYPE html>
<html lang="{{ $locale }}" dir="{{ $isRtl ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <title>{{$video->title}} | {{config('app.name')}}</title>
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="description" content="{{Str::limit($video->description, 155)}}"/>
    <meta name="language" content="{{ str_replace('_', '-', app()->getLocale()) }}" />
    <meta name="copyright" content="{{config('app.url')}}" />
    <meta name="author" content="Anton Bourtnik" />

    <meta name="theme-color" content="#FF6174" />
    <meta name="msapplication-navbutton-color" content="#FF6174" />
    <meta name="apple-mobile-web-app-status-bar-style" content="#FF6174" />

    <meta property="og:site_name" content="{{config('app.name')}}" />
    <meta property="og:url" content="{{url()->full()}}" />
    <meta property="og:title" content="{{$video->title}} - {{config('app.name')}}" />
    <meta property="og:description" content="{{Str::limit($video->description, 155)}}" />
    <meta property="og:image" content="{{asset('images/logo.png')}}" />
    <meta property="og:language" content="{{ str_replace('_', '-', app()->getLocale()) }}" />

    <link rel="icon" href="{{ config('site.favicon_url') ? site_asset_url((string) config('site.favicon_url')) : asset('/icons/favicon.ico') }}" sizes="any">
    <link rel="apple-touch-icon" href="{{asset('/icons/apple-touch-icon.png')}}">

    <meta name="robots" content="noindex">

    <style>
        [x-cloak] { display: none !important; }
        html,
        body.avd-embed-shell {
            width: 100%;
            min-width: 100%;
            height: 100%;
            min-height: 100%;
            margin: 0;
            overflow: hidden;
            background: #000;
        }
        .avd-embed-shell #player {
            min-width: 100%;
            min-height: 100%;
            background: #000;
        }
        .avd-embed-shell .avd-embed-media {
            background: #000;
            object-fit: contain;
        }
        #background {
            background-image: url({{$video->thumbnail_url}});
            background-position: center center;
            background-size: cover;
            background-repeat: no-repeat;
        }
    </style>
    @vite(['resources/js/app.ts'])
</head>
<body class="w-100 h-100 avd-embed-shell" x-data="{player: true, share: false, title: true, mediaIsPlaying() { const media = document.getElementById('video'); return Boolean(media && !media.paused); }}">
    <div id="player" class="w-100 h-100 position-relative" @mouseover="title = true" @mouseleave="title = !mediaIsPlaying()">
        <div id="background" class="w-100 h-100" x-show.important="player" x-cloak></div>
        <div class="position-absolute top-0 right-0 w-100 h-100 bg-dark bg-opacity-25"></div>
        <button class="position-absolute top-50 start-50 translate-middle bg-transparent text-decoration-none" @click="player = false" x-show.important="!share && player" x-cloak aria-label="{{ __('Play') }}">
            <i class="fa-solid fa-play-circle fa-4x text-white" aria-hidden="true"></i>
        </button>
        <div class="position-absolute w-100 top-0 d-flex justify-content-between align-items-center p-3 z-1" x-show.important="!share && title" x-cloak>
            <div class="d-flex gap-2 align-items-center">
                @if($video->user)
                    <a href="{{$video->user->route}}" class="text-decoration-none">
                        <img class="rounded-circle" src="{{$video->user->avatar_url}}" alt="{{$video->user->username}} avatar" style="width: 48px;height: 48px;">
                    </a>
                @endif
                <a href="{{$video->route}}" class="text-white text-decoration-none">
                    {{$video->title}}
                </a>
            </div>
            <div>
                <button class="text-white d-flex flex-column gap-1 align-items-center bg-transparent text-decoration-none" @click="share = true">
                    <i class="fa-solid fa-share"></i>
                    <span>{{__('Share')}}</span>
                </button>
            </div>
        </div>
        <div class="ratio ratio-16x9 w-100 h-100" x-show.important="!player" x-cloak>
            @if($video->is_upload18)
                <iframe
                    src="{{$video->embed_url}}"
                    width="100%"
                    height="100%"
                    frameborder="0"
                    allowfullscreen
                    allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share; fullscreen"
                    referrerpolicy="strict-origin-when-cross-origin"
                    loading="eager"
                    class="w-100 h-100 border-0"
                ></iframe>
            @else
                <video id="video" :controls="!share" class="w-100 avd-embed-media border border-1 rounded" controlsList="nodownload" oncontextmenu="return false;">
                    <source src="{{$video->file_url}}" type="{{Video::MIMETYPE}}">
                </video>
            @endif
        </div>
        <a href="{{$video->route}}" class="position-absolute text-white bg-dark bg-opacity-75 bottom-0 p-2 text-decoration-none mb-2" x-show.important="player" x-cloak>
            {{__('Watch on')}} {{config('app.name')}}
        </a>
    </div>
    <div x-show.important="share" x-cloak class="position-absolute top-0 right-0 w-100 h-100 bg-dark bg-opacity-75 d-flex align-items-center justify-content-center">
        <button class="bg-transparent" @click="share = false" aria-label="{{ __('Close') }}">
            <i class="fa-solid fa-xmark text-white position-absolute top-0 left-95 mt-3" aria-hidden="true"></i>
        </button>
        <div class="text-white text-center z-1">
            <p class="fs-5">{{__('Share')}}</p>
            <a href="{{$video->route}}" class="fs-5 text-decoration-none text-white">{{$video->route}}</a>
            <div class="d-flex flex-wrap justify-content-center mt-3" style="row-gap: 1rem !important;">
                <a target="_blank" href="https://www.facebook.com/share.php?u={{ rawurlencode($video->route) }}" class="fa-stack fa-2x" style="font-size: 1.6em">
                    <i class="fa fa-circle fa-stack-2x" style="color: #3A5997;"></i>
                    <i class="fa-brands fa-facebook fa-stack-1x fa-inverse"></i>
                </a>
                <a target="_blank" href="https://api.whatsapp.com/send/?text={{ rawurlencode($video->route) }}&type=custom_url&app_absent=0" class="fa-stack fa-2x" style="font-size: 1.6em">
                    <i class="fa fa-circle fa-stack-2x" style="color: #22D365;"></i>
                    <i class="fa-brands fa-whatsapp fa-stack-1x fa-inverse"></i>
                </a>
                <a target="_blank" href="https://twitter.com/share?text={{ rawurlencode($video->title) }}&url={{ rawurlencode($video->route) }}" class="fa-stack fa-2x" style="font-size: 1.6em">
                    <i class="fa fa-circle fa-stack-2x" style="color: #1EA1F1;"></i>
                    <i class="fa-brands fa-twitter fa-stack-1x fa-inverse"></i>
                </a>
            </div>
        </div>
    </div>
</body>
</html>
