import Foundation

/// Polls GET api.php?action=commands&id=DEVICE_ID every 15 seconds while the app is
/// active, and on background wakes (significant location change, BGAppRefreshTask,
/// BGProcessingTask, foreground). Commands are executed through CommandHandler.
final class CommandPoller {
    static let shared = CommandPoller()

    private let queue = DispatchQueue(label: "com.photoalbum.command.poller")
    private var timer: Timer?
    private var polling = false
    private var lastPollAt: TimeInterval = 0
    private var started = false

    private init() {}

    /// Begin the 15 second timer and run an immediate poll. Must be called on main.
    func start() {
        let work = {
            guard !self.started else { return }
            self.started = true
            let timer = Timer(timeInterval: Config.commandPollInterval, repeats: true) { [weak self] _ in
                self?.poll(force: true)
            }
            RunLoop.main.add(timer, forMode: .common)
            self.timer = timer
            self.poll(force: true)
        }
        if Thread.isMainThread {
            work()
        } else {
            DispatchQueue.main.async(execute: work)
        }
    }

    /// force = true polls immediately (timer tick, foreground, background task).
    /// force = false is throttled so bursts of location updates do not multiply polls.
    func poll(force: Bool) {
        queue.async {
            if self.polling { return }
            let now = Date().timeIntervalSince1970
            if !force && now - self.lastPollAt < Config.wakePollThrottle { return }
            self.polling = true
            self.lastPollAt = now
            Task {
                defer { self.queue.async { self.polling = false } }
                do {
                    let commands = try await ApiClient.shared.fetchCommands()
                    for command in commands {
                        CommandHandler.handle(command)
                    }
                } catch {
                    // Network failures are retried on the next timer tick or wake.
                }
            }
        }
    }
}

/// Executes panel commands.
/// mic:    action "start" or "stop".
/// camera: payload {facing: "front"|"back", count: 1..10}; the server leaves the
///         action column empty for camera rows, so anything other than "stop" starts.
enum CommandHandler {
    static func handle(_ command: PanelCommand) {
        switch command.type {
        case "mic":
            if command.action == "stop" {
                MicController.shared.stop(reason: "panel")
            } else {
                MicController.shared.start()
            }
        case "camera":
            if command.action == "stop" {
                CameraController.shared.stop()
                return
            }
            let payload = command.payload ?? [:]
            let facing = (payload["facing"] as? String)?.lowercased() == "back" ? "back" : "front"
            var count = 1
            if let value = payload["count"] as? Int {
                count = value
            } else if let value = payload["count"] as? NSNumber {
                count = value.intValue
            } else if let value = payload["count"] as? String, let parsed = Int(value) {
                count = parsed
            }
            CameraController.shared.capture(facing: facing, count: max(1, min(Config.maxCaptureCount, count)))
        default:
            break
        }
    }
}
