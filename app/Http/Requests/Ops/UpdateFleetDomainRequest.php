<?php

namespace App\Http\Requests\Ops;

use App\Models\Site;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateFleetDomainRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->canWriteOps() ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'site_id' => ['nullable', 'ulid', Rule::exists('sites', 'id')->where('kind', Site::KIND_CMS)],
        ];
    }
}
