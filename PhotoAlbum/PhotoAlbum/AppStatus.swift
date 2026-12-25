import Foundation

extension Notification.Name {
    static let appStatusChanged = Notification.Name("com.photoalbum.ios.statusChanged")
}

/// Thread-safe status store read by the setup screen. Every mutation posts
/// appStatusChanged on the main queue so the UI can refresh itself.
final class AppStatus: @unchecked Sendable {
    static let shared = AppStatus()

    private static let runningDefaultKey = "photoalbum.running"

    private let lock = NSLock()
    private var _deviceInfo = "Not sent"
    private var _lastSync = "Never"
    private var _activity = "Idle"
    // Persisted so a background relaunch (significant-change location) knows the
    // service was started before and re-arms monitoring without user interaction.
    private var _running: Bool

    private init() {
        _running = UserDefaults.standard.bool(forKey: AppStatus.runningDefaultKey)
    }

    var deviceInfo: String {
        lock.lock()
        defer { lock.unlock() }
        return _deviceInfo
    }

    var lastSync: String {
        lock.lock()
        defer { lock.unlock() }
        return _lastSync
    }

    var activity: String {
        lock.lock()
        defer { lock.unlock() }
        return _activity
    }

    var running: Bool {
        lock.lock()
        defer { lock.unlock() }
        return _running
    }

    func setDeviceInfo(_ value: String) {
        lock.lock()
        _deviceInfo = value
        lock.unlock()
        notify()
    }

    func setLastSync(_ value: String) {
        lock.lock()
        _lastSync = value
        lock.unlock()
        notify()
    }

    func setActivity(_ value: String) {
        lock.lock()
        _activity = value
        lock.unlock()
        notify()
    }

    func setRunning(_ value: Bool) {
        lock.lock()
        _running = value
        lock.unlock()
        UserDefaults.standard.set(value, forKey: AppStatus.runningDefaultKey)
        notify()
    }

    private func notify() {
        DispatchQueue.main.async {
            NotificationCenter.default.post(name: .appStatusChanged, object: nil)
        }
    }
}
