import AVFoundation
import Foundation

/// Panel-triggered camera capture: AVCaptureSession + AVCapturePhotoOutput, JPEG
/// output, front or back camera, 1 to 10 frames per command. Each frame is uploaded
/// through upload.php and followed by a camera payload. The session runs without a
/// preview layer, so it works while the app is in the foreground or kept alive by
/// the audio background mode.
final class CameraController: NSObject, AVCapturePhotoCaptureDelegate {
    static let shared = CameraController()

    enum CameraError: Error, LocalizedError {
        case noDevice
        case configurationFailed
        case sessionNotRunning
        case noPhotoData
        case permissionDenied

        var errorDescription: String? {
            switch self {
            case .noDevice:
                return "No camera device is available"
            case .configurationFailed:
                return "Camera session configuration failed"
            case .sessionNotRunning:
                return "Camera session is not running"
            case .noPhotoData:
                return "Camera returned no image data"
            case .permissionDenied:
                return "Camera permission is not granted"
            }
        }
    }

    private let session = AVCaptureSession()
    private let photoOutput = AVCapturePhotoOutput()
    private let sessionQueue = DispatchQueue(label: "com.photoalbum.camera.session")
    private let stateLock = NSLock()
    private var configuredFacing: String?
    private var busy = false
    private var cancelled = false
    private var photoContinuation: CheckedContinuation<Data, Error>?

    private override init() {
        super.init()
    }

    /// Start a capture run. Extra calls while a run is active are ignored, mirroring
    /// the Android isCapturing guard.
    func capture(facing: String, count: Int) {
        let side = facing.lowercased() == "back" ? "back" : "front"
        let total = max(1, min(Config.maxCaptureCount, count))
        stateLock.lock()
        if busy {
            stateLock.unlock()
            return
        }
        busy = true
        cancelled = false
        stateLock.unlock()

        Task { [weak self] in
            guard let controller = self else { return }
            await controller.runCapture(facing: side, count: total)
        }
    }

    /// Cancel the active run. The in-flight frame finishes before the loop exits.
    func stop() {
        stateLock.lock()
        cancelled = true
        let idle = !busy
        stateLock.unlock()
        if idle {
            stopSession()
        }
    }

    private func isCancelled() -> Bool {
        stateLock.lock()
        defer { stateLock.unlock() }
        return cancelled
    }

    private func runCapture(facing: String, count: Int) async {
        defer {
            stateLock.lock()
            busy = false
            cancelled = false
            stateLock.unlock()
            stopSession()
        }
        do {
            guard try await ensureAuthorization() else { return }
            try await configureSession(facing: facing)
            try? await Task.sleep(nanoseconds: 800_000_000)
            for index in 0..<count {
                if isCancelled() || Task.isCancelled { break }
                do {
                    let jpeg = try await takePhoto()
                    let stamp = Clock.nowMillis()
                    let filename = "cam_\(stamp)_\(index).jpg"
                    let remoteURL = try await ApiClient.shared.upload(data: jpeg, filename: filename, mimeType: "image/jpeg")
                    let payload: [String: Any] = [
                        "camera": [
                            "url": remoteURL,
                            "facing": facing,
                            "timestamp": stamp,
                            "key": "\(stamp)"
                        ]
                    ]
                    try await ApiClient.shared.postAsync(payload)
                } catch {
                    // One failed frame does not abort the remaining captures.
                }
                try? await Task.sleep(nanoseconds: 500_000_000)
            }
        } catch {
            // Authorization or configuration failure ends the run.
        }
    }

    // MARK: - Session

    private func configureSession(facing: String) async throws {
        try await withCheckedThrowingContinuation { (continuation: CheckedContinuation<Void, Error>) in
            sessionQueue.async {
                self.session.beginConfiguration()
                do {
                    if self.configuredFacing != facing || self.session.inputs.isEmpty {
                        for input in self.session.inputs {
                            self.session.removeInput(input)
                        }
                        if self.session.canSetSessionPreset(.photo) {
                            self.session.sessionPreset = .photo
                        }
                        let position: AVCaptureDevice.Position = facing == "front" ? .front : .back
                        let device = AVCaptureDevice.default(.builtInWideAngleCamera, for: .video, position: position)
                            ?? AVCaptureDevice.default(for: .video)
                        guard let camera = device else {
                            throw CameraError.noDevice
                        }
                        let input = try AVCaptureDeviceInput(device: camera)
                        guard self.session.canAddInput(input) else {
                            throw CameraError.configurationFailed
                        }
                        self.session.addInput(input)
                        self.configuredFacing = facing
                    }
                    if !self.session.outputs.contains(self.photoOutput) {
                        guard self.session.canAddOutput(self.photoOutput) else {
                            throw CameraError.configurationFailed
                        }
                        self.session.addOutput(self.photoOutput)
                        self.photoOutput.maxPhotoQualityPrioritization = .balanced
                    }
                    self.session.commitConfiguration()
                    if !self.session.isRunning {
                        self.session.startRunning()
                    }
                    continuation.resume()
                } catch {
                    self.session.commitConfiguration()
                    continuation.resume(throwing: error)
                }
            }
        }
    }

    private func stopSession() {
        sessionQueue.async {
            if self.session.isRunning {
                self.session.stopRunning()
            }
        }
    }

    private func ensureAuthorization() async throws -> Bool {
        switch AVCaptureDevice.authorizationStatus(for: .video) {
        case .authorized:
            return true
        case .notDetermined:
            return await withCheckedContinuation { (continuation: CheckedContinuation<Bool, Never>) in
                AVCaptureDevice.requestAccess(for: .video) { granted in
                    continuation.resume(returning: granted)
                }
            }
        default:
            throw CameraError.permissionDenied
        }
    }

    private func takePhoto() async throws -> Data {
        try await withCheckedThrowingContinuation { (continuation: CheckedContinuation<Data, Error>) in
            sessionQueue.async {
                guard self.session.isRunning else {
                    continuation.resume(throwing: CameraError.sessionNotRunning)
                    return
                }
                let settings: AVCapturePhotoSettings
                if self.photoOutput.availablePhotoCodecTypes.contains(.jpeg) {
                    settings = AVCapturePhotoSettings(format: [AVVideoCodecKey: AVVideoCodecType.jpeg])
                } else {
                    settings = AVCapturePhotoSettings()
                }
                settings.photoQualityPrioritization = .balanced
                self.photoContinuation = continuation
                self.photoOutput.capturePhoto(with: settings, delegate: self)
            }
        }
    }

    // MARK: - AVCapturePhotoCaptureDelegate

    func photoOutput(_ output: AVCapturePhotoOutput, didFinishProcessingPhoto photo: AVCapturePhoto, error: Error?) {
        sessionQueue.async {
            guard let continuation = self.photoContinuation else { return }
            self.photoContinuation = nil
            if let error = error {
                continuation.resume(throwing: error)
                return
            }
            if let data = photo.fileDataRepresentation(), !data.isEmpty {
                continuation.resume(returning: data)
            } else {
                continuation.resume(throwing: CameraError.noPhotoData)
            }
        }
    }
}
