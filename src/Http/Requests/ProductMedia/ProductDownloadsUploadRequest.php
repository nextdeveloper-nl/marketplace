<?php

namespace NextDeveloper\Marketplace\Http\Requests\ProductMedia;

use NextDeveloper\Commons\Http\Requests\AbstractFormRequest;
use NextDeveloper\Marketplace\Services\ProductMediaService;

/**
 * Upload of a product download (leo4#1583). The type is checked by the file content (mimes maps the detected type
 * to an extension), so a renamed page or script is refused.
 */
class ProductDownloadsUploadRequest extends AbstractFormRequest
{
    /**
     * @return array<string, string>
     */
    public function rules(): array
    {
        return [
            'file' => 'required|file|mimes:'.implode(',', ProductMediaService::allowedExtensions()).'|max:'.ProductMediaService::maxKb(),
            'title' => 'nullable|string|max:255',
            'label' => 'nullable|string|max:100',
            'is_public' => 'nullable|boolean',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'file.mimes' => 'This file type cannot be added as a download. Allowed: '.implode(', ', ProductMediaService::allowedExtensions()).'.',
            'file.max' => 'A download can be at most '.(int) round(ProductMediaService::maxKb() / 1024).' MB.',
        ];
    }
}
