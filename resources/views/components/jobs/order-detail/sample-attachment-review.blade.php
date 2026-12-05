@props(['document'])
@php
    $mime = (string) $document->mime_type;
    $inlineImage = \App\Support\SampleAttachment::inlineImage($mime);
    $isPdf = $mime === 'application/pdf';
    $size = (int) $document->size;
    $sizeLabel = $size > 0 ? ($size >= 1048576 ? number_format($size / 1048576, 1).' MB' : max(1, (int) ceil($size / 1024)).' KB') : '';
    $extension = strtoupper(pathinfo($document->name, PATHINFO_EXTENSION) ?: 'FILE');
    $openUrl = route('documents.open', $document);
    $canExport = auth()->user()->canModule('documents', 'export');
@endphp
<section class="ft-prototype-field" aria-label="Submitted sample attachment" wire:key="sample-review-image-{{ $document->id }}" x-data="{ previewFailed: false }">
    <span>Submitted sample attachment</span>
    <div class="ft-artwork-current-file-choice">
        <x-ui.file-type-badge :name="$document->name" size="sm" />
        <span class="ft-artwork-current-file-choice-copy">
            <b title="{{ $document->name }}">{{ $document->name }}</b>
            <small>{{ $extension }}{{ $sizeLabel ? ' · '.$sizeLabel : '' }}</small>
        </span>
    </div>
    @if($inlineImage)
        <div class="ft-prototype-artwork-canvas" x-show="!previewFailed">
            <div class="ft-prototype-artwork-canvas-item">
                <img src="{{ $openUrl }}" alt="Submitted sample: {{ $document->name }}" x-on:error="previewFailed = true" x-init="if ($el.complete && !$el.naturalWidth) previewFailed = true">
            </div>
        </div>
        <template x-if="previewFailed"><p class="ft-prototype-modal-copy">Image preview unavailable. Open the original file to review.</p></template>
    @endif
    @if($inlineImage || $isPdf || $canExport)
    <div class="ft-prototype-artwork-actions">
        @if($inlineImage || $isPdf)
            <x-ui.button variant="secondary" size="sm" :href="$openUrl" target="_blank" rel="noopener">{{ $isPdf ? 'View PDF' : 'View full image' }}</x-ui.button>
        @endif
        @if($canExport)
            <x-ui.button variant="secondary" size="sm" :href="route('documents.download', $document)">Download</x-ui.button>
        @endif
    </div>
    @endif
    @if(!$inlineImage && !$isPdf)
        <p class="ft-prototype-modal-copy">{{ $canExport ? 'Open the original file in a compatible application to review.' : 'Browser preview is unavailable for this file type.' }}</p>
    @endif
</section>
