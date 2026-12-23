<?php

namespace App\Rules;

use App\Models\Site;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A mail-only customer has no `site_domains` rows; its domains are its primary domain
 * and its CoMail domains. A CMS site may not take one of them.
 */
final class NotHeldByMailCustomer implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $owner = Site::mailCustomerHolding((string) $value);
        if ($owner instanceof Site) {
            $fail(__('sites.form.mail_customer_owner', [
                'value' => strtolower(trim((string) $value)),
                'site' => $owner->name,
            ]));
        }
    }
}
