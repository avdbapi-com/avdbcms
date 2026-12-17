import {UserType} from "@/types";

export type VideoType = {
    id: number,
    uuid: string,
    title: string,
    short_title : string,
    thumbnail: string,
    formated_duration: string,
    views: number,
    route: string,
    published_at: string | number,
    user: UserType
    is_private?: boolean
}

export type VideoPlayerType = {
    thumbnail: string,
    file: string|null,
    embed_url: string|null,
    is_upload18: boolean,
    duration: number,
    formated_duration: string,
    show_ad: boolean,
}

export type VideosSort = 'latest' | 'popular' | 'oldest';

// ----- Member upload (Upload18 on upload18.to, CONTRACT_130) -----

// The upload session the site mints for one file. In `node` mode the browser posts Dropzone pieces straight to
// the signed `upload_url` (no credentials); in `server` mode it streams resumable chunks to `server_chunk_url`
// and the site uploads them. The marker lets the server find the file on Upload18 even without a did.
export type Upload18UploadConfig = {
    upload_mode?: string;
    upload_url?: string | null;
    upload_expires_at?: number;
    chunk_size?: number;
    max_chunk_size?: number;
    file_field?: string;
    marker?: string;
    config_url?: string;
    status_url?: string;
    pending_url?: string;
    allow_server_fallback?: boolean;
    server_chunk_url?: string | null;
    server_chunk_size?: number;
    direct_only?: boolean;
    chunk_size_mb?: number;
    thumbnail_count?: number;
    // Any error payload the config endpoint returns (403/429/503) carries these member-safe fields.
    error?: string;
    message?: string;
    code?: string;
    retry_after?: number | null;
};

// What the upload left on Upload18: a real `did`, or only the `marker` (node still assembling) that the server
// resolves to a did later. `vid` arrives from the status endpoint once the video is ready.
export type Upload18Identifiers = {
    did: string;
    vid: string;
    marker: string;
    duplicate?: boolean;
};

// The site's answer to the "announce" call ("never lose a video"): whether a pending draft was kept, and the
// member-safe reason it was refused (another member's video, a copy Upload18 handed back, a mismatched file).
// `unregistered` is set when the site definitively could NOT keep a draft for a marker-only upload (the pending
// cap, an expired session, or exhausted retries) and there is no did to finish it — the member must be told
// rather than left on an endless "still processing" panel.
export type Upload18AnnounceResult = {
    saved: boolean;
    refused: string | null;
    unregistered?: boolean;
};

// The status endpoint's answer (CONTRACT_130 §5). Keys are read defensively; all may be absent.
export type Upload18StatusResult = {
    found?: boolean;
    ready?: boolean;
    failed?: boolean;
    vid?: string;
    did?: string;
    state?: string;
    pct?: number | null;
    eta_s?: number | null;
    zt?: string;
    duration?: string | number | null;
    duration_seconds?: number | null;
    message?: string | null;
    route?: string;
};

export enum VideoStatus {
    PUBLIC = 0,
    PRIVATE = 1,
    PLANNED = 2,
    UNLISTED = 3,
    DRAFT = 4,
    BANNED = 5,
    FAILED = 6,
}
