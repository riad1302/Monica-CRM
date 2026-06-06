<?php

namespace App\Domains\Contact\Import\Services;

use App\Domains\Contact\Dav\Services\ImportVCard;
use App\Domains\Contact\Import\Exceptions\ImportRowException;
use App\Domains\Contact\Import\ImportRow;
use App\Domains\Contact\ManageContact\Services\CreateContact;
use App\Models\ContactInformation;
use App\Models\ContactInformationType;
use App\Models\ImportJob;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;

/**
 * Imports a single parsed row into a contact.
 *
 * - CSV rows are validated field-by-field and turned into a Contact (+ email/phone)
 *   through the existing CreateContact service.
 * - vCard rows are delegated to Monica's existing ImportVCard service so we reuse
 *   the established per-field import logic.
 *
 * Any per-row problem is surfaced as an {@see ImportRowException} for the caller
 * to record; it never throws for infrastructure reasons.
 */
class ImportContactRow
{
    public function execute(ImportJob $job, ImportRow $row): void
    {
        if ($job->format === ImportJob::FORMAT_VCARD) {
            $this->importVCard($job, $row);

            return;
        }

        $this->importCsv($job, $row);
    }

    private function importCsv(ImportJob $job, ImportRow $row): void
    {
        $data = $row->data;

        [$firstName, $lastName] = $this->resolveName($data);
        $email = $this->value($data, 'email');
        $phone = $this->value($data, 'phone');

        $validator = Validator::make(
            ['name' => trim("$firstName $lastName"), 'email' => $email, 'phone' => $phone],
            [
                'name' => 'required|string|max:255',
                'email' => 'nullable|email:filter|max:255',
                'phone' => 'nullable|string|max:255',
            ],
            [
                'name.required' => 'Missing required field: name',
                'email.email' => "Invalid email: '{$email}'",
            ]
        );

        if ($validator->fails()) {
            throw new ImportRowException($validator->errors()->first());
        }

        $contact = (new CreateContact)->execute([
            'account_id' => $job->account_id,
            'author_id' => $job->user_id,
            'vault_id' => $job->vault_id,
            'first_name' => $firstName,
            'last_name' => $lastName !== '' ? $lastName : null,
            'listed' => true,
        ]);

        if ($email !== '') {
            $this->attachInformation($job, $contact->id, 'email', $email);
        }

        if ($phone !== '') {
            $this->attachInformation($job, $contact->id, 'phone', $phone);
        }
    }

    private function importVCard(ImportJob $job, ImportRow $row): void
    {
        $result = (new ImportVCard)->execute([
            'account_id' => $job->account_id,
            'author_id' => $job->user_id,
            'vault_id' => $job->vault_id,
            'entry' => Arr::get($row->data, 'vcard'),
            'behaviour' => ImportVCard::BEHAVIOUR_ADD,
        ]);

        if (isset($result['error'])) {
            throw new ImportRowException((string) ($result['reason'] ?? $result['error']));
        }
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array{0:string,1:string}
     */
    private function resolveName(array $data): array
    {
        $first = $this->value($data, 'first_name');
        $last = $this->value($data, 'last_name');

        if ($first === '' && $last === '') {
            // Fall back to a single "name" column, splitting on the first space.
            $name = $this->value($data, 'name');
            if ($name !== '') {
                $parts = explode(' ', $name, 2);
                $first = $parts[0];
                $last = $parts[1] ?? '';
            }
        }

        return [$first, $last];
    }

    private function attachInformation(ImportJob $job, string $contactId, string $type, string $value): void
    {
        $informationType = ContactInformationType::where('account_id', $job->account_id)
            ->where('type', $type)
            ->first();

        if ($informationType === null) {
            return; // account has no such type configured; skip silently
        }

        ContactInformation::create([
            'contact_id' => $contactId,
            'type_id' => $informationType->id,
            'data' => $value,
        ]);
    }

    /**
     * @param  array<string,mixed>  $data
     */
    private function value(array $data, string $key): string
    {
        return trim((string) Arr::get($data, $key, ''));
    }
}
