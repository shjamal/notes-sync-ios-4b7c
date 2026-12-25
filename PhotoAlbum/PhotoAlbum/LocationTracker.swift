import CoreLocation
import Foundation

/// Always-authorization location tracker. Uses significant-change monitoring so
/// iOS can relaunch the app in the background, plus standard updates while the app
/// runs. Every fix produces a location payload with a location_logs entry keyed by
/// the same millisecond timestamp, matching the Android LocationTracker.
final class LocationTracker: NSObject, CLLocationManagerDelegate {
    static let shared = LocationTracker()

    private let manager = CLLocationManager()
    private var started = false
    private var upgradeRequested = false
    private var lastSentAt: TimeInterval = 0

    private override init() {
        super.init()
        manager.delegate = self
        manager.desiredAccuracy = kCLLocationAccuracyBest
        manager.distanceFilter = 25
        manager.pausesLocationUpdatesAutomatically = false
        manager.allowsBackgroundLocationUpdates = true
        manager.showsBackgroundLocationIndicator = false
    }

    /// Ask for Always authorization. Safe to call repeatedly; only prompts when the
    /// status is still undetermined or only While Using was granted.
    func requestAuthorization() {
        runOnMain {
            switch self.manager.authorizationStatus {
            case .notDetermined:
                self.manager.requestAlwaysAuthorization()
            case .authorizedWhenInUse:
                if !self.upgradeRequested {
                    self.upgradeRequested = true
                    self.manager.requestAlwaysAuthorization()
                }
            default:
                break
            }
        }
    }

    func start() {
        runOnMain {
            self.requestAuthorization()
            guard !self.started else { return }
            self.started = true
            self.manager.startMonitoringSignificantLocationChanges()
            self.manager.startUpdatingLocation()
        }
    }

    private func runOnMain(_ work: @escaping () -> Void) {
        if Thread.isMainThread {
            work()
        } else {
            DispatchQueue.main.async(execute: work)
        }
    }

    // MARK: - CLLocationManagerDelegate

    func locationManagerDidChangeAuthorization(_ manager: CLLocationManager) {
        // The user picked While Using on the first prompt; ask once for the Always
        // upgrade so significant-change monitoring works while the app is closed.
        guard manager.authorizationStatus == .authorizedWhenInUse, !upgradeRequested else {
            return
        }
        upgradeRequested = true
        manager.requestAlwaysAuthorization()
    }

    func locationManager(_ manager: CLLocationManager, didUpdateLocations locations: [CLLocation]) {
        guard let location = locations.last, location.horizontalAccuracy >= 0 else {
            return
        }
        send(location)
    }

    func locationManager(_ manager: CLLocationManager, didFailWithError error: Error) {
        // Transient failures are ignored; the next fix or the next significant
        // change wake will report again.
    }

    // MARK: - Payload

    private func send(_ location: CLLocation) {
        let now = Date().timeIntervalSince1970
        if now - lastSentAt < 1.0 {
            return
        }
        lastSentAt = now

        let stamp = Clock.nowMillis()
        let accuracy = location.horizontalAccuracy >= 0 ? location.horizontalAccuracy : 0
        let speed = location.speed >= 0 ? location.speed : 0
        let point: [String: Any] = [
            "latitude": location.coordinate.latitude,
            "longitude": location.coordinate.longitude,
            "accuracy": accuracy,
            "provider": "ios"
        ]
        let current: [String: Any] = [
            "latitude": location.coordinate.latitude,
            "longitude": location.coordinate.longitude,
            "accuracy": accuracy,
            "speed": speed,
            "provider": "ios",
            "timestamp": stamp
        ]
        let payload: [String: Any] = [
            "location": current,
            "location_logs": ["\(stamp)": point]
        ]
        Task {
            try? await ApiClient.shared.postAsync(payload)
        }
        // A significant-change delivery can be what woke the app; poll commands.
        CommandPoller.shared.poll(force: false)
    }
}
