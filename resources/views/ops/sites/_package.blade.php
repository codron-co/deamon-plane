{{-- Package card of the overview tab; sites-package.js re-reads the panel after each change. --}}
<article
    id="site-package"
    class="site-card site-operation site-package"
    aria-labelledby="site-package-heading"
    data-site-package
    data-panel-url="{{ route('ops.sites.agreement.panel', $site) }}"
    data-refresh-failed="{{ __('site_packages.card.refresh_failed') }}"
>
    @include('ops.sites._package_body', $packageCard)
</article>
