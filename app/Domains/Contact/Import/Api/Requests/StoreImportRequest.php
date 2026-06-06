<?php

namespace App\Domains\Contact\Import\Api\Requests;

use Illuminate\Foundation\Http\FormRequest;

use function Safe\file_get_contents;

class StoreImportRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * Vault-level (editor) authorization is enforced in the controller against
     * the resolved vault, so we only gate authentication here.
     */
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'file' => 'required|file|max:'.(int) config('import.max_file_size_kb', 20480),
            'vault_id' => 'required|uuid',
            'format' => 'nullable|in:csv,vcard',
        ];
    }

    /**
     * Assemble the validated payload for the StartContactImport service:
     * the validated input plus the authenticated user and the file contents.
     *
     * @return array<string, mixed>
     */
    public function toServiceData(): array
    {
        $file = $this->file('file');

        return [
            'account_id' => $this->user()->account_id,
            'author_id' => $this->user()->id,
            'vault_id' => $this->validated('vault_id'),
            'format' => $this->validated('format'),
            'filename' => $file->getClientOriginalName(),
            'contents' => file_get_contents($file->getRealPath()),
        ];
    }
}
