// Barrel for the member upload helpers (CONTRACT_130 §1-§7). VideoUpload.tsx owns the orchestration and all
// member-facing text; these modules carry the mechanics: marker/file-name shaping, browser thumbnail and
// duration capture, the direct storage-node upload, and the server-side fallback.
export { captureThumbnailsFromFile, readLocalDuration } from './media';
export { buildUploadFileName, generateMarker, isValidMarker, resolveMarker, fileExtension, uploadExtension } from './marker';
export { parseNodeResponse } from './nodeResponse';
export type { NodeResponse, NodeResponseKind } from './nodeResponse';
export { NodeUploadError, resolveNodeChunkBytes, uploadToNode } from './nodeUpload';
export type { NodeUploadCallbacks, NodeUploadErrorKind, NodeUploadPhase, NodeUploadResult } from './nodeUpload';
export { uploadToServer, ServerUploadError } from './serverUpload';
export type { ServerUploadCallbacks, ServerUploadErrorCode, ServerUploadResult } from './serverUpload';
