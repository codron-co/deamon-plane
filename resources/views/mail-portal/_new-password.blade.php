{{-- New password of a person on the customer host, for $email. --}}
<input type="text" name="username" value="{{ $email }}" autocomplete="username" readonly hidden>
<div class="mp-field">
    <label for="password">Yeni şifre</label>
    <input class="mp-input" id="password" name="password" type="password" autocomplete="new-password" minlength="12" maxlength="72" required autofocus aria-describedby="password-hint">
    <p class="mp-hint" id="password-hint">En az 12 karakter. Birkaç kelimelik bir cümle hem uzun hem akılda kalır.</p>
</div>
<div class="mp-field">
    <label for="password_confirmation">Yeni şifre (tekrar)</label>
    <input class="mp-input" id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" minlength="12" maxlength="72" required>
</div>
