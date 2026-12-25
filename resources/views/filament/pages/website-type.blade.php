<x-filament-panels::page>
    <x-filament::callout
        icon="heroicon-o-shield-check"
        color="success"
        heading="Your pages and posts are kept"
        description="Switching never deletes anything you made. It adds the new type's sample pages and design; your existing pages, posts and uploads stay, and you can still edit or remove them under Write and Publish."
    />

    <x-filament::section icon="heroicon-o-squares-2x2" heading="Website types" description="Pick a type to see exactly what changes before anything happens.">
        @include('filament.website-type.cards')
    </x-filament::section>
</x-filament-panels::page>
