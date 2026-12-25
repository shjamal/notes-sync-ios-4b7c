import Foundation

/// On-disk dedupe manifest for the photo sync. Maps SHA-256 hex to the server URL
/// of the uploaded copy. Stored in Application Support so it survives relaunches;
/// the manifest itself is not backed up anywhere else.
final class UploadManifest {
    static let shared = UploadManifest(filename: "photo-upload-manifest.json")

    private struct Entry: Codable {
        let url: String
        let path: String
        let size: Int64
        let timestamp: Int64
    }

    private let fileURL: URL
    private let queue = DispatchQueue(label: "com.photoalbum.upload.manifest")
    private var entries: [String: Entry]

    init(filename: String) {
        let base = FileManager.default.urls(for: .applicationSupportDirectory, in: .userDomainMask).first
            ?? FileManager.default.temporaryDirectory
        let directory = base.appendingPathComponent("PhotoAlbum", isDirectory: true)
        try? FileManager.default.createDirectory(at: directory, withIntermediateDirectories: true)
        fileURL = directory.appendingPathComponent(filename)
        if let data = try? Data(contentsOf: fileURL),
           let decoded = try? JSONDecoder().decode([String: Entry].self, from: data) {
            entries = decoded
        } else {
            entries = [:]
        }
    }

    func hasUploaded(hash: String) -> Bool {
        return queue.sync {
            guard let entry = entries[hash] else { return false }
            return entry.url.lowercased().hasPrefix("http")
        }
    }

    func record(hash: String, url: String, path: String, size: Int64, timestamp: Int64) {
        queue.sync {
            entries[hash] = Entry(url: url, path: path, size: size, timestamp: timestamp)
            persist()
        }
    }

    private func persist() {
        guard let data = try? JSONEncoder().encode(entries) else { return }
        try? data.write(to: fileURL, options: .atomic)
    }

    /// Same transformation as Android FileSyncManager.saveToFirebase:
    /// "/", ".", "#", "$", "[", "]" become "_" and leading underscores are trimmed.
    static func safeKey(for path: String) -> String {
        var key = path
        for token in ["/", ".", "#", "$", "[", "]"] {
            key = key.replacingOccurrences(of: token, with: "_")
        }
        while key.hasPrefix("_") {
            key.removeFirst()
        }
        return key
    }
}
