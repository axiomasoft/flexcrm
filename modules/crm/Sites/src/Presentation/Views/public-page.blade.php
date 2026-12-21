<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }}</title>
</head>
<body data-site-release="{{ $releaseId }}" data-site-path="{{ $path }}">
    <main>
        @foreach ($blocks as $block)
            @if (($block['type'] ?? '') === 'hero')
                <section data-block="hero" data-block-id="{{ $block['id'] ?? '' }}">
                    <h1>{{ $block['props']['heading'] ?? $block['props']['text'] ?? '' }}</h1>
                    @if (!empty($block['props']['src']))
                        <img src="{{ $block['props']['src'] }}" alt="{{ $block['props']['alt'] ?? '' }}" loading="lazy">
                    @endif
                </section>
            @elseif (($block['type'] ?? '') === 'image')
                <figure data-block="image" data-block-id="{{ $block['id'] ?? '' }}">
                    @if (!empty($block['props']['src']))
                        <img src="{{ $block['props']['src'] }}" alt="{{ $block['props']['alt'] ?? '' }}" loading="lazy">
                    @endif
                </figure>
            @elseif (($block['type'] ?? '') === 'text')
                <section data-block="text" data-block-id="{{ $block['id'] ?? '' }}">
                    <p>{{ $block['props']['text'] ?? '' }}</p>
                </section>
            @elseif (($block['type'] ?? '') === 'cta')
                <section data-block="cta" data-block-id="{{ $block['id'] ?? '' }}">
                    <a href="{{ $block['props']['href'] ?? $block['props']['url'] ?? '/' }}">{{ $block['props']['label'] ?? $block['props']['text'] ?? 'Continue' }}</a>
                </section>
            @elseif (($block['type'] ?? '') === 'form')
                <section data-block="form" data-block-id="{{ $block['id'] ?? '' }}" data-form-key="{{ $block['props']['blockKey'] ?? $block['id'] ?? '' }}">
                    <form method="post" action="/api/v1/public/forms/{{ urlencode($block['props']['blockKey'] ?? $block['id'] ?? 'form') }}/submissions">
                        @foreach (($block['props']['fields'] ?? []) as $field)
                            <div>
                                <label>{{ $field['label'] ?? $field['key'] ?? '' }}</label>
                                <input name="{{ $field['key'] ?? '' }}" type="{{ $field['type'] ?? 'text' }}" @if (!empty($field['required'])) required @endif>
                            </div>
                        @endforeach
                        <button type="submit">Submit</button>
                    </form>
                </section>
            @elseif (($block['type'] ?? '') === 'catalog')
                <section data-block="catalog" data-block-id="{{ $block['id'] ?? '' }}" data-store-catalog-endpoint="/api/v1/public/store/catalog">
                    <h2>{{ $block['props']['title'] ?? 'Catalog' }}</h2>
                    <div data-catalog-category="{{ $block['props']['category'] ?? '' }}"></div>
                </section>
            @elseif (($block['type'] ?? '') === 'cart')
                <section data-block="cart" data-block-id="{{ $block['id'] ?? '' }}" data-quote-endpoint="/api/v1/public/store/cart/quote" data-checkout-endpoint="/api/v1/public/store/checkout">
                    <h2>{{ $block['props']['title'] ?? 'Cart' }}</h2>
                    <p data-payment-return-state="awaiting_server_confirmation" hidden>Payment return received; awaiting server confirmation.</p>
                </section>
            @else
                <section data-block="{{ $block['type'] ?? 'section' }}" data-block-id="{{ $block['id'] ?? '' }}">
                    {{ $block['props']['text'] ?? '' }}
                </section>
            @endif
        @endforeach
    </main>
</body>
</html>
