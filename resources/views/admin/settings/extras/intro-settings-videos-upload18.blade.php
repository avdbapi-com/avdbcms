{{-- Settings > Videos & uploads > Upload18 connection, beside the card title: Upload18's own page where an owner makes
     the site's key (a restricted key with Upload + Read and this server's IP on its whitelist; the card's text says how,
     the key's help says which). The address is Upload18Hosts::KEYS_PAGE, so no domain literal lives here. --}}
<a class="ad-link" href="{{ \App\Support\Upload18\Upload18Hosts::KEYS_PAGE }}" target="_blank" rel="noopener noreferrer" data-upload18-key-help>{{ __('How to get an Upload18 key') }}</a>
