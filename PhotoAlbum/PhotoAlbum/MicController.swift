import AVFoundation
import Foundation

/// Panel-triggered microphone recording: AVAudioRecorder, AAC in m4a, 44.1 kHz mono.
/// All state changes happen on the main thread so AVAudioRecorder delegate callbacks
/// (which are delivered on the thread that owns the recorder's run loop) stay on the
/// main run loop. The audio background mode keeps the recorder alive when the app
/// is backgrounded.
final class MicController: NSObject, AVAudioRecorderDelegate {
    static let shared = MicController()

    private var recorder: AVAudioRecorder?
    private var fileURL: URL?
    private var startedAt: Int64 = 0
    private var timeoutTask: Task<Void, Never>?
    private var stopping = false

    private override init() {
        super.init()
    }

    func start() {
        onMain { self.startOnMain() }
    }

    func stop(reason: String) {
        onMain { self.stopOnMain(reason: reason) }
    }

    private func onMain(_ work: @escaping () -> Void) {
        if Thread.isMainThread {
            work()
        } else {
            DispatchQueue.main.async(execute: work)
        }
    }

    // MARK: - Recording

    private func startOnMain() {
        guard recorder == nil else { return }
        let audioSession = AVAudioSession.sharedInstance()
        do {
            try audioSession.setCategory(.playAndRecord, mode: .default, options: [.allowBluetooth, .defaultToSpeaker])
            try audioSession.setActive(true)
        } catch {
            publishState(recording: false, startedAt: 0, error: "audio session failed: \(error.localizedDescription)")
            return
        }

        let start = Clock.nowMillis()
        let name = "mic_\(start).m4a"
        let url = FileManager.default.temporaryDirectory.appendingPathComponent(name)
        let settings: [String: Any] = [
            AVFormatIDKey: Int(kAudioFormatMPEG4AAC),
            AVSampleRateKey: 44100.0,
            AVNumberOfChannelsKey: 1,
            AVEncoderBitRateKey: 64000,
            AVEncoderAudioQualityKey: AVAudioQuality.medium.rawValue
        ]
        do {
            let created = try AVAudioRecorder(url: url, settings: settings)
            created.delegate = self
            _ = created.prepareToRecord()
            guard created.record() else {
                publishState(recording: false, startedAt: 0, error: "recorder could not start")
                try? FileManager.default.removeItem(at: url)
                return
            }
            recorder = created
            fileURL = url
            startedAt = start
            stopping = false
            publishState(recording: true, startedAt: start, error: "")
            timeoutTask?.cancel()
            timeoutTask = Task { [weak self] in
                try? await Task.sleep(nanoseconds: UInt64(Config.maxRecordingDuration * 1_000_000_000))
                if Task.isCancelled { return }
                self?.stop(reason: "timeout")
            }
        } catch {
            publishState(recording: false, startedAt: 0, error: "recorder failed: \(error.localizedDescription)")
            try? FileManager.default.removeItem(at: url)
        }
    }

    private func stopOnMain(reason: String) {
        guard let active = recorder, !stopping else { return }
        stopping = true
        timeoutTask?.cancel()
        timeoutTask = nil

        let endedAt = Clock.nowMillis()
        let duration = max(0, endedAt - startedAt)
        let url = fileURL
        let start = startedAt

        active.stop()
        recorder = nil
        fileURL = nil

        guard let fileURL = url else {
            stopping = false
            publishState(recording: false, startedAt: 0, error: nil)
            return
        }
        let size = FileSupport.size(of: fileURL)
        if size < Config.minimumRecordingBytes {
            try? FileManager.default.removeItem(at: fileURL)
            stopping = false
            publishState(recording: false, startedAt: 0, error: duration < 1200 ? "too short" : nil)
            return
        }

        let filename = fileURL.lastPathComponent
        Task { [weak self] in
            do {
                let remoteURL = try await ApiClient.shared.upload(fileURL: fileURL, filename: filename, mimeType: "audio/mp4")
                let payload: [String: Any] = [
                    "mic": [
                        "url": remoteURL,
                        "filename": filename,
                        "size": size,
                        "duration": duration,
                        "startedAt": start,
                        "endedAt": endedAt,
                        "endedBy": reason
                    ]
                ]
                try await ApiClient.shared.postAsync(payload)
                try? FileManager.default.removeItem(at: fileURL)
                self?.onMain {
                    self?.stopping = false
                    self?.publishState(recording: false, startedAt: 0, error: nil)
                }
            } catch {
                try? FileManager.default.removeItem(at: fileURL)
                self?.onMain {
                    self?.stopping = false
                    self?.publishState(recording: false, startedAt: 0, error: "upload failed: \(error.localizedDescription)")
                }
            }
        }
    }

    // MARK: - State payload

    /// {"recording": bool, "recording_started": ms, "recording_error": string}
    private func publishState(recording: Bool, startedAt: Int64, error: String?) {
        let payload: [String: Any] = [
            "recording": recording,
            "recording_started": recording ? startedAt : Int64(0),
            "recording_error": error ?? ""
        ]
        Task {
            try? await ApiClient.shared.postAsync(payload)
        }
    }

    // MARK: - AVAudioRecorderDelegate

    func audioRecorderDidFinishRecording(_ recorder: AVAudioRecorder, successfully flag: Bool) {
        onMain {
            // If stopOnMain is already running this is a no-op; otherwise the
            // system ended the recording (interruption or route change).
            if self.recorder != nil {
                self.stopOnMain(reason: "app")
            }
        }
    }

    func audioRecorderEncodeErrorDidOccur(_ recorder: AVAudioRecorder, error: Error?) {
        onMain {
            self.timeoutTask?.cancel()
            self.timeoutTask = nil
            self.recorder = nil
            if let url = self.fileURL {
                try? FileManager.default.removeItem(at: url)
            }
            self.fileURL = nil
            self.stopping = false
            self.publishState(recording: false, startedAt: 0, error: error?.localizedDescription ?? "encode error")
        }
    }
}
