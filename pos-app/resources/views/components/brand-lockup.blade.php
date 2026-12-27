@props([
    'title' => 'KopiTime POS',
    'subtitle' => null,
    'titleTag' => 'span',
    'icon' => 'local_cafe',
    'wrapperClass' => 'flex items-center gap-2',
    'iconWrapClass' => 'w-8 h-8 rounded-lg bg-light-primary text-light-on-primary flex items-center justify-center',
    'iconClass' => 'text-base',
    'titleClass' => 'font-headline text-headline-md text-light-on-surface',
    'subtitleClass' => 'text-sm text-slate-500 mt-1',
])

<div {{ $attributes->class([$wrapperClass]) }}>
    <div class="{{ $iconWrapClass }}">
        <span class="material-symbols-outlined {{ $iconClass }}" aria-hidden="true">{{ $icon }}</span>
    </div>

    @if ($titleTag === 'h1')
        <h1 class="{{ $titleClass }}">{{ $title }}</h1>
    @else
        <span class="{{ $titleClass }}">{{ $title }}</span>
    @endif

    @if (filled($subtitle))
        <p class="{{ $subtitleClass }}">{{ $subtitle }}</p>
    @endif
</div>
