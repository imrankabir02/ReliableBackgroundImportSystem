<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ImportRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'vault_id' => [
                'required',
                'uuid',
                Rule::exists('vaults', 'id')->where(function ($query) {
                    $query->where('account_id', $this->user()->account_id);
                }),
            ],
            'file' => [
                'required',
                'file',
                'max:20480', // Max 20MB
                'mimes:csv,txt,vcf',
            ],
        ];
    }
}
