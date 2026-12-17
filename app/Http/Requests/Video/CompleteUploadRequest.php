<?php

namespace App\Http\Requests\Video;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;

class CompleteUploadRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Upload18 may return its document ID as a number or nested object.
     * Normalize that API value before applying the strict string rules.
     */
    protected function prepareForValidation(): void
    {
        $did = $this->extractUpload18Id($this->input('did'));

        if ($did !== null) {
            $this->merge(['did' => $did]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'did' => ['required', 'string', 'max:120', 'regex:/^[A-Za-z0-9_-]+$/'],
            // Always sent, but may be empty on "Retry finishing" (the upload answer had no vid and no status check said
            // ready): the member's kept draft then takes the vid Upload18 lists; a finish without a kept draft still
            // needs it (VideoController::completeUpload() answers "check the status first").
            'vid' => ['present', 'nullable', 'string', 'max:160', 'regex:/^[A-Za-z0-9_-]+$/'],
            // The file-name marker of a node upload (1.3.0): lets the finish find a draft whose did was still a
            // "pending:<marker>" placeholder when the browser called complete. Optional.
            'marker' => ['nullable', 'string', 'regex:/^avd[a-f0-9]{16}$/'],
            'filename' => [
                'required',
                'string',
                'max:255',
                function (string $attribute, mixed $value, Closure $fail) {
                    $value = (string) $value;

                    if (preg_match('/[\/\\\\\x00-\x1F\x7F]/', $value)) {
                        $fail(__('The filename contains invalid characters.'));
                    }

                    $title = pathinfo($value, PATHINFO_FILENAME);
                    $titleMax = (int) config('validation.video.title.max', 100);

                    if ($title === '' || mb_strlen($title, 'UTF-8') > $titleMax) {
                        $fail(__('Your file name does not exceed :max characters', ['max' => $titleMax]));
                    }

                    $extension = strtolower(pathinfo($value, PATHINFO_EXTENSION));
                    $allowed = collect(explode(',', (string) config('site.upload_allowed_formats', 'mp4,webm,avi,mov,mkv')))
                        ->map(fn (string $format): string => strtolower(trim($format)))
                        ->filter()
                        ->all();

                    if ($allowed && !in_array($extension, $allowed, true)) {
                        $fail(__('The video format is not allowed.'));
                    }
                },
            ],
            'size' => ['required', 'integer', 'min:1', 'max:' . $this->maxUploadSize()],
            'duration' => 'nullable|string|max:32',
            'duration_seconds' => 'nullable|integer|min:1|max:' . max(1, (int) (config('site.upload_max_duration') ?? 3600)),
            // The length the member's browser read from the file itself (1.2.3): compared with Upload18's item.
            'file_duration' => 'nullable|numeric|min:0|max:864000',
            'thumbnails' => 'nullable|array|max:5',
            'thumbnails.*' => 'required|string',
        ];
    }

    private function maxUploadSize(): int
    {
        $plan = Auth::user()?->plan ?: 'free';
        return (int) config("plans.{$plan}.max_file_size", config('plans.free.max_file_size'));
    }

    private function extractUpload18Id(mixed $value, int $depth = 0): ?string
    {
        if (is_string($value) || is_int($value)) {
            return (string) $value;
        }

        if ($depth >= 5 || !is_array($value)) {
            return null;
        }

        foreach (['did', 'id', 'data', 'result'] as $key) {
            if (!array_key_exists($key, $value)) {
                continue;
            }

            $did = $this->extractUpload18Id($value[$key], $depth + 1);

            if ($did !== null) {
                return $did;
            }
        }

        if (array_is_list($value)) {
            foreach ($value as $item) {
                $did = $this->extractUpload18Id($item, $depth + 1);

                if ($did !== null) {
                    return $did;
                }
            }
        }

        return null;
    }
}
