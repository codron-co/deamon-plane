@php
    /** @var \Illuminate\Support\Collection<int, \App\Models\SitePackage> $sitePackages */
    $selectedPackage = old('site_package_id');
@endphp
<section class="ops-form-section" aria-labelledby="site-package-form-heading">
    <h2 id="site-package-form-heading">{{ __('site_packages.form.heading') }}</h2>
    <div class="field">
        <label class="field-label" for="site_package_id">{{ __('site_packages.fields.site_package_id') }}</label>
        <p class="field-hint">{{ __('site_packages.form.hint') }}</p>
        <select id="site_package_id" class="field-input" name="site_package_id" required>
            <option value="">{{ __('site_packages.card.choose_package') }}</option>
            @foreach ($sitePackages as $package)
                <option value="{{ $package->id }}" @selected($selectedPackage === $package->id)>{{ $package->name }}{{ $package->is_internal ? ' ('.__('site_packages.internal').')' : '' }}</option>
            @endforeach
        </select>
        @error('site_package_id') <p class="field-error" role="alert">{{ $message }}</p> @enderror
    </div>
</section>
