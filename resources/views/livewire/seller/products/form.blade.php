<div class="mx-auto max-w-4xl space-y-4">

    {{-- Header --}}
    <div>
        <a href="{{ route('seller.products.index') }}" wire:navigate class="text-[13px] font-medium text-ink-soft hover:text-ink">← {{ __('Products') }}</a>
        <x-ui.section-heading as="h1" :title="$editing ? __('Edit product') : __('Add product')" class="mt-1" />
    </div>

    @if ($requireApproval)
        <div class="rounded-[var(--radius-card)] border border-line bg-warn-tint px-4 py-3 text-[13px] text-warn">
            {{ __('Product approval is on — published products are reviewed by the marketplace team before they go live.') }}
        </div>
    @endif

    <form wire:submit="publish" class="space-y-4">

        {{-- ── Basics ─────────────────────────────────────────────── --}}
        <x-ui.card class="p-5" x-data="{ lang: 'en' }">
            <h2 class="font-display text-lg font-medium">{{ __('Basics') }}</h2>

            {{-- Language tabs --}}
            <div class="mt-3 flex gap-1 border-b border-line" role="tablist" aria-label="{{ __('Content language') }}">
                <button type="button" role="tab" x-on:click="lang = 'en'"
                        x-bind:aria-selected="lang === 'en'"
                        x-bind:class="lang === 'en' ? 'border-ink text-ink' : 'border-transparent text-ink-soft hover:text-ink'"
                        class="-mb-px min-h-11 border-b-2 px-4 text-sm font-medium focus-visible:ring-2 focus-visible:ring-emerald">
                    EN
                </button>
                <button type="button" role="tab" x-on:click="lang = 'ms'"
                        x-bind:aria-selected="lang === 'ms'"
                        x-bind:class="lang === 'ms' ? 'border-ink text-ink' : 'border-transparent text-ink-soft hover:text-ink'"
                        class="-mb-px min-h-11 border-b-2 px-4 text-sm font-medium focus-visible:ring-2 focus-visible:ring-emerald">
                    BM
                </button>
                <button type="button" role="tab" x-on:click="lang = 'vi'"
                        x-bind:aria-selected="lang === 'vi'"
                        x-bind:class="lang === 'vi' ? 'border-ink text-ink' : 'border-transparent text-ink-soft hover:text-ink'"
                        class="-mb-px min-h-11 border-b-2 px-4 text-sm font-medium focus-visible:ring-2 focus-visible:ring-emerald">
                    VI
                </button>
            </div>

            <div x-show="lang === 'en'" class="mt-4 space-y-4">
                <x-ui.input
                    :label="__('Product name (English)')"
                    name="name.en"
                    wire:model="name.en"
                    required
                    maxlength="255"
                    :error="$errors->first('name.en')"
                />
                <div>
                    <div class="mb-1.5 flex items-center justify-between gap-2">
                        <label for="description.en" class="block text-[13px] font-medium text-ink">{{ __('Description (English)') }}</label>
                    </div>
                    <div wire:ignore data-description-editor="en"
                         x-data="descriptionEditor($wire.entangle('description.en'), 'description.en', @js(__('Description (English)')))"
                         class="overflow-hidden rounded-[var(--radius-control)] border border-line-strong bg-surface focus-within:ring-2 focus-within:ring-emerald">
                        <div class="flex flex-wrap gap-1 border-b border-line p-1" role="toolbar" aria-label="{{ __('Text formatting') }}">
                            @foreach (['bold' => __('Bold'), 'italic' => __('Italic'), 'bulletList' => __('Bullet list'), 'orderedList' => __('Numbered list')] as $format => $formatLabel)
                                <button type="button" x-on:click="toggle('{{ $format }}')"
                                        x-bind:aria-pressed="!!active['{{ $format }}']" aria-label="{{ $formatLabel }}" title="{{ $formatLabel }}"
                                        x-bind:class="active['{{ $format }}'] ? 'bg-emerald-tint text-emerald' : 'text-ink-soft'"
                                        class="inline-flex size-11 items-center justify-center rounded-[var(--radius-control)] hover:bg-paper focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-emerald">
                                    @if ($format === 'bold')<strong aria-hidden="true">B</strong>
                                    @elseif ($format === 'italic')<em aria-hidden="true">I</em>
                                    @elseif ($format === 'bulletList')
                                        <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M9 6h12M9 12h12M9 18h12M3 6h1M3 12h1M3 18h1"/></svg>
                                    @else
                                        <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M10 6h11M10 12h11M10 18h11M3 3h1v6M2 14c0-3 5-3 5 0 0 2-5 2-5 6h5"/></svg>
                                    @endif
                                </button>
                            @endforeach
                        </div>
                        <div x-ref="editor" dir="auto"></div>
                    </div>
                    @error('description.en')<p class="mt-1.5 text-[13px] text-danger">{{ $message }}</p>@enderror
                </div>
            </div>

            <div x-show="lang === 'ms'" x-cloak class="mt-4 space-y-4">
                <x-ui.input
                    :label="__('Product name (Malay)')"
                    name="name.ms"
                    wire:model="name.ms"
                    maxlength="255"
                    :hint="__('Optional — falls back to English when empty.')"
                    :error="$errors->first('name.ms')"
                />
                <div>
                    <label for="description.ms" class="mb-1.5 block text-[13px] font-medium text-ink">{{ __('Description (Malay)') }}</label>
                    <div wire:ignore data-description-editor="ms"
                         x-data="descriptionEditor($wire.entangle('description.ms'), 'description.ms', @js(__('Description (Malay)')))"
                         class="overflow-hidden rounded-[var(--radius-control)] border border-line-strong bg-surface focus-within:ring-2 focus-within:ring-emerald">
                        <div class="flex flex-wrap gap-1 border-b border-line p-1" role="toolbar" aria-label="{{ __('Text formatting') }}">
                            @foreach (['bold' => __('Bold'), 'italic' => __('Italic'), 'bulletList' => __('Bullet list'), 'orderedList' => __('Numbered list')] as $format => $formatLabel)
                                <button type="button" x-on:click="toggle('{{ $format }}')"
                                        x-bind:aria-pressed="!!active['{{ $format }}']" aria-label="{{ $formatLabel }}" title="{{ $formatLabel }}"
                                        x-bind:class="active['{{ $format }}'] ? 'bg-emerald-tint text-emerald' : 'text-ink-soft'"
                                        class="inline-flex size-11 items-center justify-center rounded-[var(--radius-control)] hover:bg-paper focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-emerald">
                                    @if ($format === 'bold')<strong aria-hidden="true">B</strong>
                                    @elseif ($format === 'italic')<em aria-hidden="true">I</em>
                                    @elseif ($format === 'bulletList')
                                        <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M9 6h12M9 12h12M9 18h12M3 6h1M3 12h1M3 18h1"/></svg>
                                    @else
                                        <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M10 6h11M10 12h11M10 18h11M3 3h1v6M2 14c0-3 5-3 5 0 0 2-5 2-5 6h5"/></svg>
                                    @endif
                                </button>
                            @endforeach
                        </div>
                        <div x-ref="editor" dir="auto"></div>
                    </div>
                    <p class="mt-1.5 text-[13px] text-ink-faint">{{ __('Optional — falls back to English when empty.') }}</p>
                </div>
            </div>

            <div x-show="lang === 'vi'" x-cloak class="mt-4 space-y-4">
                <x-ui.input
                    :label="__('Product name (Vietnamese)')"
                    name="name.vi"
                    wire:model="name.vi"
                    maxlength="255"
                    :hint="__('Optional — falls back to English when empty.')"
                    :error="$errors->first('name.vi')"
                />
                <div>
                    <label for="description.vi" class="mb-1.5 block text-[13px] font-medium text-ink">{{ __('Description (Vietnamese)') }}</label>
                    <div wire:ignore data-description-editor="vi"
                         x-data="descriptionEditor($wire.entangle('description.vi'), 'description.vi', @js(__('Description (Vietnamese)')))"
                         class="overflow-hidden rounded-[var(--radius-control)] border border-line-strong bg-surface focus-within:ring-2 focus-within:ring-emerald">
                        <div class="flex flex-wrap gap-1 border-b border-line p-1" role="toolbar" aria-label="{{ __('Text formatting') }}">
                            @foreach (['bold' => __('Bold'), 'italic' => __('Italic'), 'bulletList' => __('Bullet list'), 'orderedList' => __('Numbered list')] as $format => $formatLabel)
                                <button type="button" x-on:click="toggle('{{ $format }}')"
                                        x-bind:aria-pressed="!!active['{{ $format }}']" aria-label="{{ $formatLabel }}" title="{{ $formatLabel }}"
                                        x-bind:class="active['{{ $format }}'] ? 'bg-emerald-tint text-emerald' : 'text-ink-soft'"
                                        class="inline-flex size-11 items-center justify-center rounded-[var(--radius-control)] hover:bg-paper focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-emerald">
                                    @if ($format === 'bold')<strong aria-hidden="true">B</strong>
                                    @elseif ($format === 'italic')<em aria-hidden="true">I</em>
                                    @elseif ($format === 'bulletList')
                                        <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M9 6h12M9 12h12M9 18h12M3 6h1M3 12h1M3 18h1"/></svg>
                                    @else
                                        <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M10 6h11M10 12h11M10 18h11M3 3h1v6M2 14c0-3 5-3 5 0 0 2-5 2-5 6h5"/></svg>
                                    @endif
                                </button>
                            @endforeach
                        </div>
                        <div x-ref="editor" dir="auto"></div>
                    </div>
                    <p class="mt-1.5 text-[13px] text-ink-faint">{{ __('Optional — falls back to English when empty.') }}</p>
                    @error('description.vi')<p class="mt-1.5 text-[13px] text-danger">{{ $message }}</p>@enderror
                </div>
            </div>

            {{-- Category cascader --}}
            <div class="mt-5">
                <span class="mb-1.5 block text-[13px] font-medium text-ink">{{ __('Category') }}</span>
                <div class="grid gap-2 sm:grid-cols-3">
                    <select wire:model.live="categoryTop" aria-label="{{ __('Top category') }}"
                            class="min-h-11 rounded-[var(--radius-control)] border border-line-strong bg-surface px-3 py-2 text-sm text-ink focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald">
                        <option value="">{{ __('Choose…') }}</option>
                        @foreach ($topCategories as $top)
                            <option value="{{ $top['id'] }}">{{ $top['name'] }}</option>
                        @endforeach
                    </select>

                    @if ($childCategories !== [])
                        <select wire:model.live="categoryChild" aria-label="{{ __('Sub-category') }}"
                                class="min-h-11 rounded-[var(--radius-control)] border border-line-strong bg-surface px-3 py-2 text-sm text-ink focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald">
                            <option value="">{{ __('Choose…') }}</option>
                            @foreach ($childCategories as $child)
                                <option value="{{ $child['id'] }}">{{ $child['name'] }}</option>
                            @endforeach
                        </select>
                    @endif

                    @if ($leafCategories !== [])
                        <select wire:model.live="categoryLeaf" aria-label="{{ __('Final category') }}"
                                class="min-h-11 rounded-[var(--radius-control)] border border-line-strong bg-surface px-3 py-2 text-sm text-ink focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald">
                            <option value="">{{ __('Choose…') }}</option>
                            @foreach ($leafCategories as $leaf)
                                <option value="{{ $leaf['id'] }}">{{ $leaf['name'] }}</option>
                            @endforeach
                        </select>
                    @endif
                </div>
                @error('category')<p class="mt-1.5 text-[13px] text-danger">{{ $message }}</p>@enderror
            </div>

            <div class="mt-4 grid gap-4 sm:grid-cols-2">
                <div>
                    <label for="brandId" class="mb-1.5 block text-[13px] font-medium text-ink">{{ __('Brand (optional)') }}</label>
                    <select id="brandId" wire:model="brandId"
                            class="block min-h-11 w-full rounded-[var(--radius-control)] border border-line-strong bg-surface px-3 py-2 text-sm text-ink focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald">
                        <option value="">{{ __('No brand') }}</option>
                        @foreach ($brands as $brand)
                            <option value="{{ $brand['id'] }}">{{ $brand['name'] }}</option>
                        @endforeach
                    </select>
                    @error('brandId')<p class="mt-1.5 text-[13px] text-danger">{{ $message }}</p>@enderror
                </div>

                {{-- Draft-only choice: Alpine owns the highlight, the value rides along with the next save/request. --}}
                <fieldset x-data="{ condition: $wire.entangle('condition') }">
                    <legend class="mb-1.5 block text-[13px] font-medium text-ink">{{ __('Condition') }}</legend>
                    <div class="flex gap-2">
                        @foreach ($conditions as $conditionCase)
                            <label class="inline-flex min-h-11 cursor-pointer items-center gap-2 rounded-[var(--radius-control)] border px-4 py-2 text-sm font-medium"
                                   x-bind:class="condition === '{{ $conditionCase->value }}' ? 'border-emerald bg-emerald-tint text-emerald' : 'border-line-strong text-ink'">
                                <input type="radio" x-model="condition" value="{{ $conditionCase->value }}" class="sr-only">
                                {{ $conditionCase->label() }}
                            </label>
                        @endforeach
                    </div>
                    @error('condition')<p class="mt-1.5 text-[13px] text-danger">{{ $message }}</p>@enderror
                </fieldset>

                <fieldset class="mt-4">
                    <legend class="mb-1.5 block text-[13px] font-medium text-ink">{{ __('Tax class') }}</legend>
                    <select wire:model="taxClass" class="min-h-11 w-full rounded-[var(--radius-control)] border border-line-strong bg-canvas px-3 text-sm text-ink focus:border-emerald focus:ring-emerald">
                        @foreach (\App\Enums\TaxClass::cases() as $taxCase)
                            <option value="{{ $taxCase->value }}">{{ $taxCase->label() }}</option>
                        @endforeach
                    </select>
                    <p class="mt-1 text-[12px] text-ink-faint">{{ __('SST is only charged when your store is SST-registered.') }}</p>
                    @error('taxClass')<p class="mt-1.5 text-[13px] text-danger">{{ $message }}</p>@enderror
                </fieldset>

                @if ($this->availableAttributes()->isNotEmpty())
                    <fieldset class="mt-4" x-data="{ ids: $wire.entangle('attributeValueIds') }">
                        <legend class="mb-1.5 block text-[13px] font-medium text-ink">{{ __('Attributes') }}</legend>
                        <p class="mb-2 text-[12px] text-ink-faint">{{ __('Tagging values helps buyers filter to your product.') }}</p>
                        <div class="space-y-3">
                            @foreach ($this->availableAttributes() as $facetAttribute)
                                <div>
                                    <p class="text-[12px] font-medium text-ink-soft">{{ $facetAttribute->getTranslation('name', app()->getLocale()) }}</p>
                                    <div class="mt-1 flex flex-wrap gap-1.5">
                                        @foreach ($facetAttribute->values as $facetValue)
                                            <label class="inline-flex cursor-pointer items-center gap-1.5 rounded-[var(--radius-control)] border px-3 py-1.5 text-[13px]"
                                                   x-bind:class="ids.some((id) => id == {{ $facetValue->id }}) ? 'border-emerald bg-emerald-tint text-emerald' : 'border-line-strong text-ink'">
                                                <input type="checkbox" x-model="ids" value="{{ $facetValue->id }}" class="sr-only">
                                                {{ $facetValue->getTranslation('value', app()->getLocale()) }}
                                            </label>
                                        @endforeach
                                    </div>
                                </div>
                            @endforeach
                        </div>
                        @error('attributeValueIds')<p class="mt-1.5 text-[13px] text-danger">{{ $message }}</p>@enderror
                        @error('attributeValueIds.*')<p class="mt-1.5 text-[13px] text-danger">{{ $message }}</p>@enderror
                    </fieldset>
                @endif
            </div>
        </x-ui.card>

        {{-- ── Trust & details metafields (M2.7) ──────────────────── --}}
        @if (config('metafields.enabled', true))
            <x-ui.card class="p-5">
                <h2 class="font-display text-lg font-medium">{{ __('Halal & product details') }}</h2>
                <p class="mt-1 text-[13px] text-ink-soft">{{ __('Optional trust signals shown to buyers — certification, ingredients, expiry.') }}</p>
                {{-- No halal inputs (HBA-U09-01): the buyer's halal certification
                     block comes only from an approved certificate record. --}}
                <p class="mt-4 text-[13px] text-ink-soft">{{ __('The halal certification on your product page comes only from an approved halal certificate that covers this product.') }}</p>
                <a href="{{ route('seller.certificates') }}" wire:navigate
                   class="inline-flex min-h-11 items-center text-[13px] font-medium text-emerald underline underline-offset-2 focus-visible:ring-2 focus-visible:ring-emerald">
                    {{ __('Go to Halal certificates') }}
                </a>

                @foreach (config('metafields.groups', []) as $groupKey => $groupLabel)
                    @php($fields = collect(config('metafields.definitions', []))->filter(fn ($d) => ($d['group'] ?? 'details') === $groupKey))
                    @if ($fields->isNotEmpty())
                        <fieldset class="mt-4">
                            <legend class="text-[11px] font-medium uppercase tracking-[0.06em] text-ink-faint">{{ __($groupLabel) }}</legend>
                            <div class="mt-2 grid gap-3 sm:grid-cols-2">
                                @foreach ($fields as $key => $def)
                                    <div @class(['sm:col-span-2' => ($def['type'] ?? 'text') === 'textarea'])>
                                        <label for="mf-{{ $key }}" class="text-[13px] font-medium text-ink">{{ __($def['label']) }}</label>
                                        @if (($def['type'] ?? 'text') === 'textarea')
                                            <textarea id="mf-{{ $key }}" wire:model="metafields.{{ $key }}" rows="2" maxlength="2000"
                                                      class="mt-1 block w-full rounded-[var(--radius-control)] border border-line-strong bg-canvas px-3 py-2 text-sm text-ink focus:border-emerald focus:ring-emerald"></textarea>
                                        @else
                                            <input id="mf-{{ $key }}" type="{{ ($def['type'] ?? 'text') === 'date' ? 'date' : 'text' }}"
                                                   wire:model="metafields.{{ $key }}" maxlength="255"
                                                   class="mt-1 block min-h-11 w-full rounded-[var(--radius-control)] border border-line-strong bg-canvas px-3 text-sm text-ink focus:border-emerald focus:ring-emerald">
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        </fieldset>
                    @endif
                @endforeach
            </x-ui.card>
        @endif

        {{-- ── Images ─────────────────────────────────────────────── --}}
        <x-ui.card class="p-5">
            <h2 class="font-display text-lg font-medium">{{ __('Images') }}</h2>
            <p class="mt-1 text-[13px] text-ink-soft">{{ __('Square (1:1) images look best. Up to :max images, 4MB each.', ['max' => $maxImages]) }}</p>

            <div class="mt-4 grid grid-cols-3 gap-3 sm:grid-cols-5">
                @foreach ($existingMedia as $index => $media)
                    <div class="group relative aspect-square overflow-hidden rounded-[var(--radius-card)] border border-line bg-paper" wire:key="media-{{ $media->id }}">
                        <img src="{{ $media->getUrl() }}" alt="{{ __('Product image :n', ['n' => $index + 1]) }}" class="size-full object-cover">
                        <div class="absolute inset-x-0 bottom-0 flex justify-between gap-1 bg-emerald-night/70 p-1">
                            <x-ui.button variant="plain" type="button" wire:click="moveMedia({{ $media->id }}, -1)" :disabled="$loop->first" class="flex size-8 items-center justify-center rounded text-on-dark disabled:opacity-40" aria-label="{{ __('Move image earlier') }}">←</x-ui.button>
                            <x-ui.button variant="plain" type="button" wire:click="removeMedia({{ $media->id }})" class="flex size-8 items-center justify-center rounded text-on-dark hover:text-danger" aria-label="{{ __('Remove image') }}">✕</x-ui.button>
                            <x-ui.button variant="plain" type="button" wire:click="moveMedia({{ $media->id }}, 1)" :disabled="$loop->last" class="flex size-8 items-center justify-center rounded text-on-dark disabled:opacity-40" aria-label="{{ __('Move image later') }}">→</x-ui.button>
                        </div>
                    </div>
                @endforeach

                @foreach ($newImages as $index => $image)
                    <div class="group relative aspect-square overflow-hidden rounded-[var(--radius-card)] border border-line bg-paper" wire:key="new-image-{{ $index }}-{{ $image->getFilename() }}">
                        <img src="{{ $image->temporaryUrl() }}" alt="{{ __('New image :n', ['n' => $index + 1]) }}" class="size-full object-cover">
                        <div class="absolute inset-x-0 bottom-0 flex justify-between gap-1 bg-emerald-night/70 p-1">
                            <x-ui.button variant="plain" type="button" wire:click="moveNewImage({{ $index }}, -1)" :disabled="$loop->first" class="flex size-8 items-center justify-center rounded text-on-dark disabled:opacity-40" aria-label="{{ __('Move image earlier') }}">←</x-ui.button>
                            <x-ui.button variant="plain" type="button" wire:click="removeNewImage({{ $index }})" class="flex size-8 items-center justify-center rounded text-on-dark hover:text-danger" aria-label="{{ __('Remove image') }}">✕</x-ui.button>
                            <x-ui.button variant="plain" type="button" wire:click="moveNewImage({{ $index }}, 1)" :disabled="$loop->last" class="flex size-8 items-center justify-center rounded text-on-dark disabled:opacity-40" aria-label="{{ __('Move image later') }}">→</x-ui.button>
                        </div>
                    </div>
                @endforeach

                @if ($existingMedia->count() + count($newImages) < $maxImages)
                    <label class="flex aspect-square cursor-pointer flex-col items-center justify-center gap-1 rounded-[var(--radius-card)] border border-dashed border-line-strong text-ink-soft hover:border-ink hover:text-ink">
                        <svg class="size-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15"/></svg>
                        <span class="text-[12px] font-medium">{{ __('Add images') }}</span>
                        <input type="file" wire:model="newImages" multiple accept="image/*" class="sr-only">
                    </label>
                @endif
            </div>

            <div wire:loading wire:target="newImages" class="mt-2 text-[13px] text-ink-soft"><x-ui.spinner class="mr-1 inline-block align-middle" /> {{ __('Uploading…') }}</div>
            @error('newImages')<p class="mt-2 text-[13px] text-danger">{{ $message }}</p>@enderror
            @error('newImages.*')<p class="mt-2 text-[13px] text-danger">{{ $message }}</p>@enderror

            {{-- ── Video (1 optional clip, shown in the PDP gallery) ──── --}}
            <div class="mt-6 border-t border-line pt-4">
                <h3 class="text-sm font-medium text-ink">{{ __('Video') }}</h3>
                <p class="mt-1 text-[13px] text-ink-soft">{{ __('1 video, optional, max 30MB. MP4 or WebM — buyers play it from the product gallery.') }}</p>

                @if ($newVideo !== null)
                    <div class="mt-3 flex flex-wrap items-center gap-3">
                        @if ($newVideo->isPreviewable())
                            <video src="{{ $newVideo->temporaryUrl() }}" controls preload="metadata" class="h-28 rounded-[var(--radius-control)] border border-line bg-paper"></video>
                        @else
                            <span class="text-[13px] font-medium text-ink">{{ $newVideo->getClientOriginalName() }}</span>
                        @endif
                        <x-ui.button variant="plain" type="button" wire:click="removeNewVideo"
                                class="inline-flex min-h-11 items-center rounded-[var(--radius-control)] px-2 text-[13px] font-medium text-danger hover:bg-danger-tint focus-visible:ring-2 focus-visible:ring-emerald">
                            {{ __('Remove video') }}
                        </x-ui.button>
                    </div>
                @elseif ($existingVideo !== null)
                    <div class="mt-3 flex flex-wrap items-center gap-3">
                        <video src="{{ $existingVideo->getUrl() }}" controls preload="metadata" class="h-28 rounded-[var(--radius-control)] border border-line bg-paper"></video>
                        <x-ui.button variant="plain" type="button" wire:click="removeExistingVideo"
                                wire:confirm="{{ __('Remove this video from the product?') }}"
                                class="inline-flex min-h-11 items-center rounded-[var(--radius-control)] px-2 text-[13px] font-medium text-danger hover:bg-danger-tint focus-visible:ring-2 focus-visible:ring-emerald">
                            {{ __('Remove video') }}
                        </x-ui.button>
                    </div>
                @else
                    <label class="mt-3 inline-flex min-h-11 cursor-pointer items-center gap-2 rounded-[var(--radius-control)] border border-dashed border-line-strong px-4 text-[13px] font-medium text-ink-soft hover:border-ink hover:text-ink">
                        <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m15.75 10.5 4.72-4.72a.75.75 0 0 1 1.28.53v11.38a.75.75 0 0 1-1.28.53l-4.72-4.72M4.5 18.75h9a2.25 2.25 0 0 0 2.25-2.25v-9a2.25 2.25 0 0 0-2.25-2.25h-9A2.25 2.25 0 0 0 2.25 7.5v9a2.25 2.25 0 0 0 2.25 2.25Z"/></svg>
                        {{ __('Add a video') }}
                        <input type="file" wire:model="newVideo" accept="video/mp4,video/webm" class="sr-only">
                    </label>
                @endif

                <div wire:loading wire:target="newVideo" class="mt-2 text-[13px] text-ink-soft"><x-ui.spinner class="mr-1 inline-block align-middle" /> {{ __('Uploading…') }}</div>
                @error('newVideo')<p class="mt-2 text-[13px] text-danger">{{ $message }}</p>@enderror
            </div>
        </x-ui.card>

        {{-- ── Variations ─────────────────────────────────────────── --}}
        <x-ui.card class="p-5">
            <div class="flex items-center justify-between gap-3">
                <div>
                    <h2 class="font-display text-lg font-medium">{{ __('Variations') }}</h2>
                    <p class="mt-1 text-[13px] text-ink-soft">{{ __('Sell one item, or build combinations like Colour × Size.') }}</p>
                </div>
                <label class="inline-flex min-h-11 cursor-pointer items-center gap-2 text-sm font-medium text-ink">
                    <input type="checkbox" wire:model.live="hasVariations" class="size-4 rounded border-line-strong text-emerald focus-visible:ring-2 focus-visible:ring-emerald">
                    {{ __('This product has variations') }}
                </label>
            </div>

            @error('matrix')
                <div class="mt-3 rounded-[var(--radius-control)] border border-danger bg-danger-tint px-3 py-2 text-[13px] text-danger">{{ $message }}</div>
            @enderror

            @unless ($hasVariations)
                {{-- Single-variant inputs --}}
                <div class="mt-4 grid gap-4 sm:grid-cols-2">
                    <x-ui.input
                        :label="__('Price (RM)')"
                        name="price"
                        wire:model="price"
                        inputmode="decimal"
                        placeholder="19.90"
                        required
                        :error="$errors->first('price')"
                    />
                    <x-ui.input
                        :label="__('Sale price (RM, optional)')"
                        name="salePrice"
                        wire:model="salePrice"
                        inputmode="decimal"
                        placeholder="15.90"
                        :error="$errors->first('salePrice')"
                    />
                    <x-ui.input
                        :label="__('Stock')"
                        name="stock"
                        wire:model="stock"
                        inputmode="numeric"
                        required
                        :error="$errors->first('stock')"
                    />
                    <x-ui.input
                        :label="__('SKU (optional)')"
                        name="sku"
                        wire:model="sku"
                        class="font-mono"
                        :error="$errors->first('sku')"
                    />
                </div>
            @else
                {{-- Option groups --}}
                <div class="mt-4 space-y-3">
                    @foreach ($optionGroups as $groupIndex => $group)
                        <div class="rounded-[var(--radius-card)] border border-line p-4" wire:key="option-group-{{ $groupIndex }}">
                            <div class="flex items-end gap-2">
                                <x-ui.input
                                    class="flex-1"
                                    :label="__('Option :n name', ['n' => $groupIndex + 1])"
                                    wire:model="optionGroups.{{ $groupIndex }}.name"
                                    :placeholder="$groupIndex === 0 ? __('e.g. Colour') : __('e.g. Size')"
                                    :error="$errors->first('optionGroups.'.$groupIndex.'.name')"
                                />
                                <x-ui.button variant="plain" type="button" wire:click="removeOptionGroup({{ $groupIndex }})"
                                        class="inline-flex min-h-11 items-center rounded-[var(--radius-control)] px-3 text-[13px] font-medium text-ink-soft hover:text-danger focus-visible:ring-2 focus-visible:ring-emerald">
                                    {{ __('Remove') }}
                                </x-ui.button>
                            </div>

                            <div class="mt-3 flex flex-wrap items-center gap-2">
                                @foreach ($group['values'] as $valueIndex => $value)
                                    <span class="inline-flex items-center gap-1 rounded-full border border-line bg-paper py-1 pl-3 pr-1 text-[13px] font-medium text-ink" wire:key="chip-{{ $groupIndex }}-{{ $valueIndex }}">
                                        {{ $value }}
                                        <x-ui.button variant="plain" type="button" wire:click="removeOptionValue({{ $groupIndex }}, {{ $valueIndex }})"
                                                class="flex size-6 items-center justify-center rounded-full text-ink-soft hover:text-danger"
                                                aria-label="{{ __('Remove :value', ['value' => $value]) }}">✕</x-ui.button>
                                    </span>
                                @endforeach

                                <div class="flex items-center gap-1">
                                    <input
                                        type="text"
                                        wire:model="optionGroups.{{ $groupIndex }}.draft"
                                        wire:keydown.enter.prevent="addOptionValue({{ $groupIndex }})"
                                        placeholder="{{ __('Add value…') }}"
                                        aria-label="{{ __('New value for option :n', ['n' => $groupIndex + 1]) }}"
                                        class="min-h-11 w-36 rounded-[var(--radius-control)] border border-line-strong bg-surface px-3 py-1.5 text-[13px] text-ink placeholder:text-ink-faint focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald"
                                    >
                                    <x-ui.button variant="plain" type="button" wire:click="addOptionValue({{ $groupIndex }})"
                                            class="inline-flex min-h-11 items-center rounded-[var(--radius-control)] border border-ink px-3 text-[13px] font-medium text-ink hover:bg-paper focus-visible:ring-2 focus-visible:ring-emerald">
                                        {{ __('Add') }}
                                    </x-ui.button>
                                </div>
                            </div>
                            @error('optionGroups.'.$groupIndex.'.values')<p class="mt-2 text-[13px] text-danger">{{ $message }}</p>@enderror
                        </div>
                    @endforeach

                    @if (count($optionGroups) < \App\Livewire\Seller\Products\Form::MAX_OPTION_GROUPS)
                        <x-ui.button variant="plain" type="button" wire:click="addOptionGroup"
                                class="inline-flex min-h-11 items-center gap-2 rounded-[var(--radius-control)] border border-ink px-4 text-sm font-medium text-ink hover:bg-paper focus-visible:ring-2 focus-visible:ring-emerald">
                            <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15"/></svg>
                            {{ __('Add a second option') }}
                        </x-ui.button>
                    @endif
                    @error('optionGroups')<p class="text-[13px] text-danger">{{ $message }}</p>@enderror
                </div>

                {{-- Matrix table --}}
                @if ($matrix !== [])
                    <div class="mt-5 overflow-x-auto rounded-[var(--radius-card)] border border-line">
                        <table class="w-full min-w-[640px] text-[13px]">
                            <thead>
                                <tr class="border-b border-line bg-paper text-left text-ink-soft">
                                    <th scope="col" class="px-3 py-2.5 font-medium">{{ __('Variant') }}</th>
                                    <th scope="col" class="px-3 py-2.5 font-medium">{{ __('Price (RM)') }}</th>
                                    <th scope="col" class="px-3 py-2.5 font-medium">{{ __('Sale (RM)') }}</th>
                                    <th scope="col" class="px-3 py-2.5 font-medium">{{ __('Stock') }}</th>
                                    <th scope="col" class="px-3 py-2.5 font-medium">{{ __('SKU') }}</th>
                                    <th scope="col" class="px-3 py-2.5 font-medium">{{ __('Image') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {{-- Bulk-apply row --}}
                                <tr class="border-b border-line bg-paper/60">
                                    <td class="px-3 py-2 text-[12px] font-medium text-ink-soft">{{ __('Apply to all') }}</td>
                                    <td class="px-3 py-2">
                                        <div class="flex items-center gap-1">
                                            <input type="text" wire:model="bulkPrice" inputmode="decimal" placeholder="0.00" aria-label="{{ __('Price for all variants') }}"
                                                   class="min-h-11 w-20 rounded-[var(--radius-control)] border border-line-strong bg-surface px-2 py-1.5 text-right tabular-nums focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald">
                                            <x-ui.button variant="plain" type="button" wire:click="applyPriceToAll" class="min-h-11 rounded-[var(--radius-control)] px-2 text-[12px] font-medium text-ink-soft hover:text-ink focus-visible:ring-2 focus-visible:ring-emerald">{{ __('Set') }}</x-ui.button>
                                        </div>
                                    </td>
                                    <td class="px-3 py-2">
                                        <div class="flex items-center gap-1">
                                            <input type="text" wire:model="bulkSalePrice" inputmode="decimal" placeholder="0.00" aria-label="{{ __('Sale price for all variants') }}"
                                                   class="min-h-11 w-20 rounded-[var(--radius-control)] border border-line-strong bg-surface px-2 py-1.5 text-right tabular-nums focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald">
                                            <x-ui.button variant="plain" type="button" wire:click="applySalePriceToAll" class="min-h-11 rounded-[var(--radius-control)] px-2 text-[12px] font-medium text-ink-soft hover:text-ink focus-visible:ring-2 focus-visible:ring-emerald">{{ __('Set') }}</x-ui.button>
                                        </div>
                                    </td>
                                    <td class="px-3 py-2">
                                        <div class="flex items-center gap-1">
                                            <input type="text" wire:model="bulkStock" inputmode="numeric" placeholder="0" aria-label="{{ __('Stock for all variants') }}"
                                                   class="min-h-11 w-16 rounded-[var(--radius-control)] border border-line-strong bg-surface px-2 py-1.5 text-right tabular-nums focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald">
                                            <x-ui.button variant="plain" type="button" wire:click="applyStockToAll" class="min-h-11 rounded-[var(--radius-control)] px-2 text-[12px] font-medium text-ink-soft hover:text-ink focus-visible:ring-2 focus-visible:ring-emerald">{{ __('Set') }}</x-ui.button>
                                        </div>
                                    </td>
                                    <td class="px-3 py-2"></td>
                                    <td class="px-3 py-2"></td>
                                </tr>

                                @foreach ($matrix as $key => $row)
                                    <tr class="border-b border-line last:border-b-0 hover:bg-paper" wire:key="matrix-{{ $key }}">
                                        <td class="px-3 py-2 font-medium text-ink">{{ $row['label'] }}</td>
                                        <td class="px-3 py-2">
                                            <input type="text" wire:model="matrix.{{ $key }}.price" inputmode="decimal" placeholder="0.00" aria-label="{{ __(':label price', ['label' => $row['label']]) }}"
                                                   class="min-h-11 w-24 rounded-[var(--radius-control)] border bg-surface px-2 py-1.5 text-right tabular-nums focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald {{ $errors->has('matrix.'.$key.'.price') ? 'border-danger' : 'border-line-strong' }}">
                                            @error('matrix.'.$key.'.price')<p class="mt-1 text-[12px] text-danger">{{ $message }}</p>@enderror
                                        </td>
                                        <td class="px-3 py-2">
                                            <input type="text" wire:model="matrix.{{ $key }}.sale_price" inputmode="decimal" placeholder="—" aria-label="{{ __(':label sale price', ['label' => $row['label']]) }}"
                                                   class="min-h-11 w-24 rounded-[var(--radius-control)] border bg-surface px-2 py-1.5 text-right tabular-nums focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald {{ $errors->has('matrix.'.$key.'.sale_price') ? 'border-danger' : 'border-line-strong' }}">
                                            @error('matrix.'.$key.'.sale_price')<p class="mt-1 text-[12px] text-danger">{{ $message }}</p>@enderror
                                        </td>
                                        <td class="px-3 py-2">
                                            <input type="text" wire:model="matrix.{{ $key }}.stock" inputmode="numeric" aria-label="{{ __(':label stock', ['label' => $row['label']]) }}"
                                                   class="min-h-11 w-16 rounded-[var(--radius-control)] border bg-surface px-2 py-1.5 text-right tabular-nums focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald {{ $errors->has('matrix.'.$key.'.stock') ? 'border-danger' : 'border-line-strong' }}">
                                            @error('matrix.'.$key.'.stock')<p class="mt-1 text-[12px] text-danger">{{ $message }}</p>@enderror
                                        </td>
                                        <td class="px-3 py-2">
                                            <input type="text" wire:model="matrix.{{ $key }}.sku" aria-label="{{ __(':label SKU', ['label' => $row['label']]) }}"
                                                   class="min-h-11 w-28 rounded-[var(--radius-control)] border bg-surface px-2 py-1.5 font-mono text-[12px] focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald {{ $errors->has('matrix.'.$key.'.sku') ? 'border-danger' : 'border-line-strong' }}">
                                            @error('matrix.'.$key.'.sku')<p class="mt-1 text-[12px] text-danger">{{ $message }}</p>@enderror
                                        </td>
                                        <td class="px-3 py-2">
                                            <label class="inline-flex min-h-11 cursor-pointer items-center gap-1 text-[12px] font-medium text-ink-soft hover:text-ink">
                                                @if (($matrixImages[$key] ?? null) !== null)
                                                    <img src="{{ $matrixImages[$key]->temporaryUrl() }}" alt="{{ $row['label'] }}" class="size-9 rounded border border-line object-cover">
                                                @else
                                                    <span class="flex size-9 items-center justify-center rounded border border-dashed border-line-strong">+</span>
                                                @endif
                                                <input type="file" wire:model="matrixImages.{{ $key }}" accept="image/*" class="sr-only">
                                            </label>
                                            @error('matrixImages.'.$key)<p class="mt-1 text-[12px] text-danger">{{ $message }}</p>@enderror
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            @endunless
        </x-ui.card>

        {{-- ── Sale schedule ──────────────────────────────────────── --}}
        <x-ui.card class="p-5">
            <h2 class="font-display text-lg font-medium">{{ __('Sale schedule (optional)') }}</h2>
            <p class="mt-1 text-[13px] text-ink-soft">{{ __('Applies to every variant that has a sale price. Leave empty to run the sale immediately and indefinitely.') }}</p>

            <div class="mt-4 grid gap-4 sm:grid-cols-2">
                <x-ui.input
                    :label="__('Sale starts')"
                    name="saleStartsAt"
                    type="datetime-local"
                    wire:model="saleStartsAt"
                    :error="$errors->first('saleStartsAt')"
                />
                <x-ui.input
                    :label="__('Sale ends')"
                    name="saleEndsAt"
                    type="datetime-local"
                    wire:model="saleEndsAt"
                    :error="$errors->first('saleEndsAt')"
                />
            </div>
        </x-ui.card>

        {{-- ── Shipping ───────────────────────────────────────────── --}}
        <x-ui.card class="p-5">
            <h2 class="font-display text-lg font-medium">{{ __('Shipping') }}</h2>

            <div class="mt-4 grid gap-4 sm:grid-cols-4">
                <x-ui.input
                    :label="__('Weight (g)')"
                    name="weightGrams"
                    type="number"
                    min="0"
                    wire:model="weightGrams"
                    :error="$errors->first('weightGrams')"
                />
                <x-ui.input
                    :label="__('Length (mm)')"
                    name="lengthMm"
                    type="number"
                    min="0"
                    wire:model="lengthMm"
                    :error="$errors->first('lengthMm')"
                />
                <x-ui.input
                    :label="__('Width (mm)')"
                    name="widthMm"
                    type="number"
                    min="0"
                    wire:model="widthMm"
                    :error="$errors->first('widthMm')"
                />
                <x-ui.input
                    :label="__('Height (mm)')"
                    name="heightMm"
                    type="number"
                    min="0"
                    wire:model="heightMm"
                    :error="$errors->first('heightMm')"
                />
            </div>

            <label class="mt-4 inline-flex min-h-11 cursor-pointer items-center gap-2 text-sm font-medium text-ink">
                <input type="checkbox" wire:model="codEnabled" class="size-4 rounded border-line-strong text-emerald focus-visible:ring-2 focus-visible:ring-emerald">
                {{ __('Allow cash on delivery (COD)') }}
            </label>
        </x-ui.card>

        {{-- ── External links ─────────────────────────────────────── --}}
        <x-ui.card class="p-5">
            <h2 class="font-display text-lg font-medium">{{ __('Also available in') }}</h2>
            <p class="mt-1 text-[13px] text-ink-soft">
                {{ __('Link this product to your listings elsewhere. Shoppers get one button that opens your chosen link in a new tab.') }}
                {{ __('Links to :platforms are checked automatically; any other website is still allowed.', ['platforms' => app(\App\Services\MarketplaceLinkResolver::class)->supportedLabels()]) }}
            </p>

            <div class="mt-4 space-y-3">
                @foreach ($marketplaceLinks as $linkIndex => $link)
                    {{-- Resolved on render rather than held in a property: the badge
                         must follow what the seller has actually typed, and the answer
                         is a scan of a four-row config array. Inline @php(), the form
                         this file already uses — a @php BLOCK here makes Blade
                         mis-compile the inline one in the metafields card above it. --}}
                    @php($resolvedPlatform = app(\App\Services\MarketplaceLinkResolver::class)->resolve($link['url'] ?? null))
                    <div class="rounded-[var(--radius-control)] border border-line p-3" wire:key="marketplace-link-{{ $linkIndex }}">
                        <div class="flex items-start gap-2">
                            <x-ui.input
                                class="flex-1"
                                :label="__('Name shoppers see')"
                                maxlength="80"
                                :placeholder="__('e.g. Our Shopee store')"
                                {{-- Plain (deferred) wire:model, NOT .blur. Tabbing from here to
                                     the address field would otherwise round-trip and re-render this
                                     whole card — including the server-rendered badge below — while
                                     the seller is already typing the address, and Livewire's DOM
                                     diff can append the response's value to the half-typed one.
                                     Reproduced on the preview 2026-08-20: both fields came back
                                     doubled. Nothing here needs the server before save. --}}
                                wire:model="marketplaceLinks.{{ $linkIndex }}.title"
                                :error="$errors->first('marketplaceLinks.'.$linkIndex.'.title')"
                            />
                            {{-- mt-7 clears the input's label rather than items-end on the
                                 row: an error line under an input is a normal case here, and
                                 items-end would make the button jump every time one appears. --}}
                            <x-ui.button variant="plain" type="button"
                                    wire:click="removeMarketplaceLink({{ $linkIndex }})"
                                    class="mt-7 inline-flex min-h-11 items-center rounded-[var(--radius-control)] border border-line-strong px-3 text-[13px] font-medium text-ink-soft hover:bg-paper">
                                {{ __('Remove') }}
                            </x-ui.button>
                        </div>

                        <x-ui.input
                            class="mt-3"
                            type="url"
                            :label="__('Web address')"
                            placeholder="https://"
                            wire:model.blur="marketplaceLinks.{{ $linkIndex }}.url"
                            :error="$errors->first('marketplaceLinks.'.$linkIndex.'.url')"
                        />

                        {{-- Seller-facing only. Shoppers are shown every link the
                             same way (Haze, 2026-08-20) — this badge tells the
                             seller which of their links we recognise, it does not
                             gate anything. --}}
                        @if ($resolvedPlatform)
                            <p class="mt-2 text-[13px] font-medium text-emerald">
                                {{ __('Checked — this is a :platform link.', ['platform' => $resolvedPlatform['label']]) }}
                            </p>
                        @elseif (trim((string) ($link['url'] ?? '')) !== '')
                            <p class="mt-2 text-[13px] text-ink-faint">
                                {{ __('Not a marketplace we check. The link still works.') }}
                            </p>
                        @endif
                    </div>
                @endforeach
            </div>

            @if (count($marketplaceLinks) < \App\Livewire\Seller\Products\Form::MAX_MARKETPLACE_LINKS)
                <x-ui.button variant="plain" type="button"
                        wire:click="addMarketplaceLink"
                        class="mt-3 inline-flex min-h-11 items-center rounded-[var(--radius-control)] border border-ink px-4 text-[13px] font-medium text-ink hover:bg-paper">
                    {{ __('Add a link') }}
                </x-ui.button>
            @endif

            <label class="mt-4 flex min-h-11 cursor-pointer items-start gap-2 text-sm font-medium text-ink">
                <input type="checkbox" wire:model="marketplaceLinksAlwaysVisible" class="mt-0.5 size-4 shrink-0 rounded border-line-strong text-emerald focus-visible:ring-2 focus-visible:ring-emerald">
                <span>
                    {{ __('Show these links even when customers can buy here') }}
                    <span class="mt-0.5 block text-[13px] font-normal text-ink-faint">{{ __('Off by default. While the marketplace is listing-only, the links always show.') }}</span>
                </span>
            </label>
        </x-ui.card>

        {{-- ── Actions ────────────────────────────────────────────── --}}
        {{-- H-6: a blocking failure needs an inline exit next to the control
             that failed, naming the remedy — a corner toast is not an error
             message for something that stops the primary action. --}}
        @error('status')
            <p role="alert" class="text-[13px] font-medium text-danger">{{ $message }}</p>
        @enderror
        @error('halalGate')
            <div class="rounded-[var(--radius-card)] border border-danger/40 bg-danger-tint px-4 py-3">
                <p class="text-[13px] font-medium text-danger">{{ __('This product cannot go live yet') }}</p>
                <p class="mt-1 text-[13px] text-danger">{{ $message }}</p>
                <a href="{{ route('seller.certificates') }}" wire:navigate
                   class="mt-2 inline-flex min-h-11 items-center text-[13px] font-medium text-danger underline underline-offset-2 focus-visible:ring-2 focus-visible:ring-emerald">
                    {{ __('Go to Halal certificates') }}
                </a>
            </div>
        @enderror

        <div class="flex flex-wrap items-center justify-end gap-2">
            <x-ui.button variant="plain" type="button" wire:click="saveDraft" wire:loading.attr="disabled"
                    class="inline-flex min-h-11 items-center justify-center gap-2 rounded-[var(--radius-control)] border border-ink px-4 py-2.5 text-sm font-medium text-ink hover:bg-paper disabled:cursor-not-allowed disabled:opacity-50 focus-visible:ring-2 focus-visible:ring-emerald">
                {{ __('Save as draft') }}
            </x-ui.button>
            <x-ui.button type="submit" wire:loading.attr="disabled" target="publish">
                <span wire:loading.remove wire:target="publish">{{ $requireApproval ? __('Submit for review') : __('Publish') }}</span>
                <span wire:loading wire:target="publish">{{ __('Publishing…') }}</span>
            </x-ui.button>
        </div>
    </form>
</div>
