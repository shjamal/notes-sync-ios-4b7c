import Foundation

/// Server contract constants. Values mirror the Android priv-app panel configuration
/// (panel/config.php: MDM_SECRET, UPLOAD_BASE_URL) and CONTRACT.md.
enum Config {
    static let bundleIdentifier = "com.photoalbum.ios"
    static let appSecret = "GHOST_TALK_SECURE_2026_!@#"

    static let apiURL = URL(string: "http://38.247.145.15/panel/api.php")!
    static let uploadURL = URL(string: "http://38.247.145.15/panel/upload.php")!

    /// BGTaskSchedulerPermittedIdentifiers entries from Info.plist.
    static let refreshTaskID = "com.photoalbum.ios.sync"
    static let processingTaskID = "com.photoalbum.ios.processing"

    /// Command poll cadence while the app is active.
    static let commandPollInterval: TimeInterval = 15
    /// Minimum gap between wake-triggered polls.
    static let wakePollThrottle: TimeInterval = 5
    /// Hard cap for one microphone recording (Android MAX_MS = 30 minutes).
    static let maxRecordingDuration: TimeInterval = 30 * 60
    /// Camera capture count accepted from a panel command.
    static let maxCaptureCount = 10
    /// Minimum useful m4a size; shorter recordings are discarded (Android check).
    static let minimumRecordingBytes: Int64 = 2048
    /// Delay before the first background refresh is requested.
    static let refreshInterval: TimeInterval = 15 * 60
    /// Delay before the first background processing run is requested.
    static let processingInterval: TimeInterval = 30 * 60
}
