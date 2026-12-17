<?php

namespace App\Http\Requests\Video;

/**
 * POST /api/videos/upload18/pending: the member's browser says Upload18 has the whole file. Its answer carried a did (the
 * node's final chunk) or, when the node answered "assembling" without one, only the file-name marker ("avd" + 16 hex).
 * At least one of did and marker is required. The same file rules as the finish (CompleteUploadRequest); the vid may still
 * be empty; file_duration is the length the browser read from the file; duplicate is Upload18's own "duplicate" field.
 */
class PendingUploadRequest extends CompleteUploadRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = parent::rules();

        return [
            'did' => ['required_without:marker', 'nullable', 'string', 'max:120', 'regex:/^[A-Za-z0-9_-]+$/'],
            'marker' => ['required_without:did', 'nullable', 'string', 'regex:/^avd[a-f0-9]{16}$/'],
            'vid' => ['nullable', 'string', 'max:160', 'regex:/^[A-Za-z0-9_-]+$/'],
            'filename' => $rules['filename'],
            'size' => $rules['size'],
            'file_duration' => $rules['file_duration'],
            'duplicate' => ['nullable', 'boolean'],
        ];
    }
}
