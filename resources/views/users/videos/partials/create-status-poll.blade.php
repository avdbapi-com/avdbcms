{{-- The Upload18 draft completion poll and failed notice (AVDBCMS 1.3.0): the 10 s create-status check, its stop
     on is_failed, the ready-refresh notice and the failed notice, whose <template> sits here too because the script
     finds it by id (document.getElementById('upload18-failed-notice')). The server-thumbnail capture that used to
     share this partial was retired in 1.3.0 (browser thumbnails only), so this is no longer a verbatim, guarded
     copy. Keep the 1.2.3 poll timing and the R1-006 reload rule below. --}}
@push('scripts')
    @if ($video->is_draft && ! $video->embed_code)
        {{-- Shown by the completion check below when the upload failed while this page was open (Upload18 never finished
             it, or its video is not the member's file): why, and the way to the studio list, where it shows Failed. --}}
        <template id="upload18-failed-notice">
            <div class="alert alert-danger shadow-lg position-fixed d-flex align-items-center gap-3" role="alert" data-upload18-failed-notice
                 style="right:1rem;bottom:1rem;z-index:1080;max-width:min(440px,calc(100vw - 2rem));">
                <i class="fa-solid fa-circle-exclamation flex-shrink-0" aria-hidden="true"></i>
                <div class="flex-grow-1" style="min-width:0" data-upload18-failed-message>{{ __('The processing of your video failed.') }}</div>
                <a class="btn btn-sm btn-light text-nowrap flex-shrink-0" href="{{ locale_url(route('user.videos.index')) }}">{{ __('Manage videos') }}</a>
            </div>
        </template>
    @endif
@endpush
@push('scripts')
    <script>
        document.addEventListener('alpine:init', () => {
            const planned_value = document.getElementById('planned_value').textContent;
            Alpine.data('planned', (initial) => ({
                value: initial,
                date: initial ? '{{old('scheduled_at')}}' : '',
                update(e) {
                    this.value = e.target.options[e.target.selectedIndex].index == planned_value;
                }
            }));
        })

        document.addEventListener("DOMContentLoaded", function(event) {
            if (window.PRIVATE_CHANNEL) {
                window.PRIVATE_CHANNEL.listen('.video.uploaded', (data) => {
                    window.dispatchEvent(new CustomEvent('uploaded'));
                    setTimeout(() => {
                        window.dispatchEvent(new CustomEvent('terminate', {detail: data}));
                    }, 4000)
                });
            }

            const VIDEO_ID = {{ $video->id }};
            const CREATE_STATUS_ENDPOINT = @json(route('videos.create-status', ['video' => $video->id], false));
            const SHOULD_POLL_UPLOAD_COMPLETION = @json((bool) ($video->is_draft && !$video->embed_code));
            {{-- 1.2.3 (R1-006, owner-approved 2026-10-27): the page was printed with this draft's pictures; the completion
                 check reloads it only when the state CHANGED since then (the Upload18 embed arrived, or the first ready
                 picture appeared), and never twice for the same state (the state that caused a reload is remembered for
                 this draft in this tab). Before, a draft with a ready picture but no embed reloaded itself on every
                 check, for as long as it was open. --}}
            const READY_AT_RENDER = {{ $video->thumbnails->whereIn('status', [\App\Enums\ThumbnailStatus::GENERATED, \App\Enums\ThumbnailStatus::UPLOADED])->count() > 0 ? 'true' : 'false' }};
            const RELOAD_KEY = 'tp_reload_' + VIDEO_ID;
            // This draft's own form (the layout may have a search form before it).
            const form = document.querySelector('form[data-video-draft-form]') || document.querySelector('form');
            let formDirty = false;

            if (form) {
                form.addEventListener('input', function () {
                    formDirty = true;
                }, {capture: true});
                form.addEventListener('change', function () {
                    formDirty = true;
                }, {capture: true});
            }

            function showReadyRefreshNotice() {
                if (document.getElementById('video-ready-refresh-notice')) return;

                const notice = document.createElement('div');
                notice.id = 'video-ready-refresh-notice';
                notice.className = 'alert alert-info shadow-lg position-fixed d-flex align-items-center gap-3';
                notice.style.cssText = 'right:1rem;bottom:1rem;z-index:1080;max-width:min(420px,calc(100vw - 2rem));';
                notice.innerHTML =
                    '<div class="flex-grow-1">{{ __("Video processing is complete.") }}</div>' +
                    '<button type="button" class="btn btn-sm btn-primary">{{ __("Refresh") }}</button>';
                notice.querySelector('button')?.addEventListener('click', function () {
                    window.location.reload();
                });
                document.body.appendChild(notice);
            }

            // The upload failed while this page was open: say why (the check's message, else the general one), point to the
            // studio list where it shows Failed, and stop. No reload: a failed draft cannot be edited (its page is refused).
            function showUploadFailed(message) {
                if (document.querySelector('body > [data-upload18-failed-notice]')) return;

                const template = document.getElementById('upload18-failed-notice');
                const notice = template ? template.content.firstElementChild.cloneNode(true) : null;
                if (!notice) return;

                const text = notice.querySelector('[data-upload18-failed-message]');
                if (text && typeof message === 'string' && message !== '') text.textContent = message;
                document.body.appendChild(notice);

                // The preview box said "Processing ..." and "You will receive a notification ...": now it says why not.
                document.querySelectorAll('[data-video-processing-box]').forEach(function (box) {
                    const line = document.createElement('div');
                    line.className = 'fw-bold text-danger';
                    line.setAttribute('data-upload18-failed-box', '');
                    line.textContent = text ? text.textContent : '';
                    box.replaceChildren(line);
                });
                if (form) {
                    form.querySelectorAll('button[type="submit"]').forEach(function (button) {
                        button.disabled = true;
                    });
                }
            }

            function pollUploadCompletion() {
                if (!SHOULD_POLL_UPLOAD_COMPLETION) return;

                const poll = async () => {
                    try {
                        const response = await fetch(CREATE_STATUS_ENDPOINT, {
                            headers: {
                                'Accept': 'application/json',
                                'X-Requested-With': 'XMLHttpRequest',
                            },
                            credentials: 'same-origin',
                        });

                        if (!response.ok) {
                            // 403: the upload failed meanwhile (the scheduler checked it); 404: the draft is gone.
                            if (response.status === 403 || response.status === 404) {
                                clearInterval(timer);
                                if (response.status === 403) showUploadFailed('');
                            }
                            return;
                        }

                        const data = await response.json();

                        // This check failed it (Upload18 never finished it, or its video is not the member's file).
                        if (data.is_failed) {
                            clearInterval(timer);
                            showUploadFailed(data.message || '');
                            return;
                        }

                        const ready = data.ready_thumbnail_count > 0;
                        if (data.has_embed_code || (ready && !READY_AT_RENDER)) {
                            const reached = (data.has_embed_code ? 'embed' : 'no-embed') + '|' + (ready ? 'ready' : 'no-picture');
                            let reloadedFor = null;
                            try { reloadedFor = sessionStorage.getItem(RELOAD_KEY); } catch (e) {}
                            {{-- this state already reloaded the page once: keep checking (the embed may still come), never
                                 reload for the same state again --}}
                            if (reloadedFor === reached) return;
                            clearInterval(timer);
                            if (formDirty) {
                                showReadyRefreshNotice();
                            } else {
                                try { sessionStorage.setItem(RELOAD_KEY, reached); } catch (e) {}
                                window.location.reload();
                            }
                        }
                    } catch (e) {
                    }
                };

                const timer = setInterval(poll, 10000);
                setTimeout(poll, 3000);
            }

            pollUploadCompletion();
        })
    </script>
@endpush
