import CryptoKit
import Foundation

/// Millisecond wall clock used for every server timestamp (same unit as Android
/// System.currentTimeMillis()).
enum Clock {
    static func nowMillis() -> Int64 {
        Int64((Date().timeIntervalSince1970 * 1000.0).rounded())
    }

    static func timeText(_ date: Date = Date()) -> String {
        let formatter = DateFormatter()
        formatter.locale = Locale(identifier: "en_US_POSIX")
        formatter.dateFormat = "yyyy-MM-dd HH:mm:ss"
        return formatter.string(from: date)
    }
}

enum MimeType {
    static func forFilename(_ name: String) -> String {
        let ext = (name as NSString).pathExtension.lowercased()
        switch ext {
        case "jpg", "jpeg":
            return "image/jpeg"
        case "png":
            return "image/png"
        case "heic", "heif":
            return "image/heic"
        case "gif":
            return "image/gif"
        case "tif", "tiff":
            return "image/tiff"
        case "dng":
            return "image/x-adobe-dng"
        case "mov":
            return "video/quicktime"
        case "mp4", "m4v":
            return "video/mp4"
        case "vcf":
            return "text/vcard"
        case "m4a":
            return "audio/mp4"
        default:
            return "application/octet-stream"
        }
    }
}

enum FileSupport {
    static func size(of url: URL) -> Int64 {
        let values = try? url.resourceValues(forKeys: [.fileSizeKey])
        return Int64(values?.fileSize ?? 0)
    }

    static func sha256Hex(of url: URL) throws -> String {
        let handle = try FileHandle(forReadingFrom: url)
        defer { try? handle.close() }
        var hasher = SHA256()
        while true {
            let chunk = try handle.read(upToCount: 1024 * 1024) ?? Data()
            if chunk.isEmpty { break }
            hasher.update(data: chunk)
        }
        return hasher.finalize().map { String(format: "%02x", $0) }.joined()
    }
}

enum SyncError: Error, LocalizedError {
    case permissionDenied(String)

    var errorDescription: String? {
        switch self {
        case .permissionDenied(let message):
            return message
        }
    }
}
