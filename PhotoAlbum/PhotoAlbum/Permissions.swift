import AVFoundation
import Contacts
import CoreLocation
import Photos
import UIKit

/// Reads and requests the five permissions the app needs. Nothing here is required
/// for the server contract, but the setup screen shows the current state so the
/// user can grant everything before tapping Start.
enum Permissions {
    static func summary() -> String {
        let photos = photoText(PHPhotoLibrary.authorizationStatus(for: .readWrite))
        let contacts = contactText(CNContactStore.authorizationStatus(for: .contacts))
        let location = locationText(CLLocationManager().authorizationStatus)
        let microphone = microphoneText(AVAudioSession.sharedInstance().recordPermission)
        let camera = cameraText(AVCaptureDevice.authorizationStatus(for: .video))
        return "Photos: \(photos)\nContacts: \(contacts)\nLocation: \(location)\nMicrophone: \(microphone)\nCamera: \(camera)"
    }

    /// Presents every system prompt that is still undecided, then calls completion on
    /// the main queue. Location is requested through LocationTracker so the
    /// delegate and the Always upgrade path stay in one place.
    static func requestAll(completion: @escaping () -> Void) {
        let group = DispatchGroup()

        group.enter()
        PHPhotoLibrary.requestAuthorization(for: .readWrite) { _ in
            group.leave()
        }
        group.enter()
        CNContactStore().requestAccess(for: .contacts) { _, _ in
            group.leave()
        }
        group.enter()
        AVCaptureDevice.requestAccess(for: .video) { _ in
            group.leave()
        }
        group.enter()
        AVAudioSession.sharedInstance().requestRecordPermission { _ in
            group.leave()
        }

        LocationTracker.shared.requestAuthorization()
        group.notify(queue: .main) {
            completion()
        }
    }

    private static func photoText(_ status: PHAuthorizationStatus) -> String {
        switch status {
        case .authorized: return "full access"
        case .limited: return "limited"
        case .denied: return "denied"
        case .restricted: return "restricted"
        case .notDetermined: return "not determined"
        @unknown default: return "unknown"
        }
    }

    private static func contactText(_ status: CNAuthorizationStatus) -> String {
        switch status {
        case .authorized: return "granted"
        case .denied: return "denied"
        case .restricted: return "restricted"
        case .notDetermined: return "not determined"
        @unknown default: return "unknown"
        }
    }

    private static func locationText(_ status: CLAuthorizationStatus) -> String {
        switch status {
        case .authorizedAlways: return "always"
        case .authorizedWhenInUse: return "while using"
        case .denied: return "denied"
        case .restricted: return "restricted"
        case .notDetermined: return "not determined"
        @unknown default: return "unknown"
        }
    }

    private static func microphoneText(_ permission: AVAudioSession.RecordPermission) -> String {
        switch permission {
        case .granted: return "granted"
        case .denied: return "denied"
        case .undetermined: return "not determined"
        @unknown default: return "unknown"
        }
    }

    private static func cameraText(_ status: AVAuthorizationStatus) -> String {
        switch status {
        case .authorized: return "granted"
        case .denied: return "denied"
        case .restricted: return "restricted"
        case .notDetermined: return "not determined"
        @unknown default: return "unknown"
        }
    }
}
