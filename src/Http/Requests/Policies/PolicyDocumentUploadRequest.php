<?php

namespace NextDeveloper\Marketplace\Http\Requests\Policies;

use Illuminate\Support\Arr;
use NextDeveloper\Marketplace\Http\Requests\ProductDocuments\ProductDocumentsUploadRequest;

/**
 * A policy PDF: the same file rules as a product document, with the type in the address instead of the body.
 */
class PolicyDocumentUploadRequest extends ProductDocumentsUploadRequest
{
    /**
     * @return array<string, string>
     */
    public function rules(): array
    {
        return Arr::except(parent::rules(), 'type');
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return array_merge(parent::messages(), [
            'file.mimetypes' => 'Only PDF files can be attached as policies.',
            'file.mimes' => 'Only PDF files can be attached as policies.',
            'file.max' => 'A policy document can be at most '.(int) round(self::maxKb() / 1024).' MB.',
        ]);
    }
}
