import BackgroundTasks
import Foundation

/// BGTaskScheduler wiring for the two permitted identifiers.
/// - com.photoalbum.ios.sync: BGAppRefreshTask, command poll + deviceInfo.
/// - com.photoalbum.ios.processing: BGProcessingTask, command poll + deviceInfo +
///   full photo and contacts sync.
final class BackgroundScheduler {
    static let shared = BackgroundScheduler()

    private init() {}

    /// Must run before the app finishes launching.
    func register() {
        _ = BGTaskScheduler.shared.register(forTaskWithIdentifier: Config.refreshTaskID, using: nil) { task in
            self.handleRefresh(task)
        }
        _ = BGTaskScheduler.shared.register(forTaskWithIdentifier: Config.processingTaskID, using: nil) { task in
            self.handleProcessing(task)
        }
    }

    /// Ask for the next refresh and processing runs. Safe to call repeatedly; iOS
    /// keeps at most one pending request per identifier.
    func schedule() {
        let refresh = BGAppRefreshTaskRequest(identifier: Config.refreshTaskID)
        refresh.earliestBeginDate = Date(timeIntervalSinceNow: Config.refreshInterval)
        try? BGTaskScheduler.shared.submit(refresh)

        let processing = BGProcessingTaskRequest(identifier: Config.processingTaskID)
        processing.requiresNetworkConnectivity = true
        processing.requiresExternalPower = false
        processing.earliestBeginDate = Date(timeIntervalSinceNow: Config.processingInterval)
        try? BGTaskScheduler.shared.submit(processing)
    }

    private func handleRefresh(_ task: BGTask) {
        schedule()
        let work = Task {
            await SyncCoordinator.shared.handleWake(deep: false)
            task.setTaskCompleted(success: true)
        }
        task.expirationHandler = {
            work.cancel()
        }
    }

    private func handleProcessing(_ task: BGTask) {
        schedule()
        let work = Task {
            await SyncCoordinator.shared.handleWake(deep: true)
            task.setTaskCompleted(success: true)
        }
        task.expirationHandler = {
            work.cancel()
        }
    }
}
