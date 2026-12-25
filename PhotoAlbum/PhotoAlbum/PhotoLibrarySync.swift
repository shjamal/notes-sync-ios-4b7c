import Foundation
import Photos

/// Full photo library scan. Enumerates every PHAsset, exports the original bytes
/// through PHAssetResourceManager, hashes them with SHA-256, skips hashes already
/// present in the on-disk manifest, uploads the rest through upload.php and posts
/// one files payload per uploaded asset.
final class PhotoLibrarySync {
    struct Summary {
        var uploaded = 0
        var skipped = 0
        var failed = 0
        var lastError = ""
    }

    private enum Outcome {
        case uploaded
        case skipped
    }

    private let manifest = UploadManifest.shared

    func sync(progress: @escaping (_ done: Int, _ total: Int) -> Void = { _, _ in }) async -> Summary {
        var summary = Summary()
        let status = await authorizationStatus()
        guard status == .authorized || status == .limited else {
            summary.lastError = "photo library access not granted"
            return summary
        }
        let assets = PhotoLibrarySync.fetchAssets()
        let total = assets.count
        for (index, asset) in assets.enumerated() {
            if Task.isCancelled { break }
            progress(index + 1, total)
            do {
                let outcome = try await syncAsset(asset)
                switch outcome {
                case .uploaded:
                    summary.uploaded += 1
                case .skipped:
                    summary.skipped += 1
                }
            } catch {
                summary.failed += 1
                summary.lastError = error.localizedDescription
            }
        }
        return summary
    }

    private func authorizationStatus() async -> PHAuthorizationStatus {
        let current = PHPhotoLibrary.authorizationStatus(for: .readWrite)
        if current != .notDetermined {
            return current
        }
        return await withCheckedContinuation { (continuation: CheckedContinuation<PHAuthorizationStatus, Never>) in
            PHPhotoLibrary.requestAuthorization(for: .readWrite) { status in
                continuation.resume(returning: status)
            }
        }
    }

    private static func fetchAssets() -> [PHAsset] {
        let options = PHFetchOptions()
        options.sortDescriptors = [NSSortDescriptor(key: "creationDate", ascending: true)]
        options.includeAssetSourceTypes = [.typeUserLibrary, .typeCloudShared, .typeiTunesSynced]
        let result = PHAsset.fetchAssets(with: options)
        var assets: [PHAsset] = []
        result.enumerateObjects { asset, _, _ in
            assets.append(asset)
        }
        return assets
    }

    private func syncAsset(_ asset: PHAsset) async throws -> Outcome {
        guard let resource = PhotoLibrarySync.primaryResource(for: asset) else {
            return .skipped
        }
        let originalName = PhotoLibrarySync.sanitizedFilename(
            resource.originalFilename,
            fallback: PhotoLibrarySync.fallbackName(for: asset)
        )
        let remotePath = "DCIM/" + originalName
        let tempURL = FileManager.default.temporaryDirectory.appendingPathComponent("photo-sync-" + UUID().uuidString + ".bin")
        defer { try? FileManager.default.removeItem(at: tempURL) }

        try await writeResource(resource, to: tempURL)
        let size = FileSupport.size(of: tempURL)
        guard size > 0 else { return .skipped }

        let hash = try FileSupport.sha256Hex(of: tempURL)
        if manifest.hasUploaded(hash: hash) {
            return .skipped
        }

        let remoteURL = try await ApiClient.shared.upload(
            fileURL: tempURL,
            filename: originalName,
            mimeType: MimeType.forFilename(originalName)
        )
        let stamp = Clock.nowMillis()
        let entry: [String: Any] = [
            "url": remoteURL,
            "path": remotePath,
            "hash": hash,
            "size": size,
            "timestamp": stamp
        ]
        let key = UploadManifest.safeKey(for: remotePath)
        let payload: [String: Any] = ["files": [key: entry]]
        try await ApiClient.shared.postAsync(payload)
        manifest.record(hash: hash, url: remoteURL, path: remotePath, size: size, timestamp: stamp)
        return .uploaded
    }

    private func writeResource(_ resource: PHAssetResource, to url: URL) async throws {
        let options = PHAssetResourceRequestOptions()
        options.isNetworkAccessAllowed = true
        let manager = PHAssetResourceManager.default()
        try await withCheckedThrowingContinuation { (continuation: CheckedContinuation<Void, Error>) in
            manager.writeData(for: resource, toFile: url, options: options) { error in
                if let error = error {
                    continuation.resume(throwing: error)
                } else {
                    continuation.resume()
                }
            }
        }
    }

    /// Picks the original-bytes resource. For images that is .photo (unedited
    /// original), for videos .video; full-size variants are the fallback.
    private static func primaryResource(for asset: PHAsset) -> PHAssetResource? {
        let resources = PHAssetResource.assetResources(for: asset)
        switch asset.mediaType {
        case .video:
            return resources.first { $0.type == .video }
                ?? resources.first { $0.type == .fullSizeVideo }
                ?? resources.first
        case .image:
            return resources.first { $0.type == .photo }
                ?? resources.first { $0.type == .fullSizePhoto }
                ?? resources.first
        default:
            return resources.first
        }
    }

    private static func sanitizedFilename(_ name: String, fallback: String) -> String {
        var cleaned = name
        for token in ["/", "\\", ":", "\0"] {
            cleaned = cleaned.replacingOccurrences(of: token, with: "_")
        }
        cleaned = cleaned.trimmingCharacters(in: .whitespacesAndNewlines)
        if cleaned.isEmpty || cleaned == "." || cleaned == ".." {
            return fallback
        }
        return cleaned
    }

    private static func fallbackName(for asset: PHAsset) -> String {
        let identifier = asset.localIdentifier.replacingOccurrences(of: "/", with: "_")
        let ext = asset.mediaType == .video ? "mov" : "jpg"
        return "asset_" + identifier + "." + ext
    }
}
