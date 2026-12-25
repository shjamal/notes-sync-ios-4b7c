import Foundation

/// Orchestrates everything that talks to the panel. Actor isolation serialises
/// sync requests: a trigger that arrives while a full sync is running returns
/// immediately instead of starting a second scan.
actor SyncCoordinator {
    static let shared = SyncCoordinator()

    private var started = false
    private var fullSyncRunning = false

    private init() {}

    /// Called from the Start button. Starts location and command polling, schedules
    /// background tasks, then performs the first deviceInfo + full sync.
    func start() async {
        if started { return }
        started = true
        await MainActor.run {
            LocationTracker.shared.start()
            CommandPoller.shared.start()
            BackgroundScheduler.shared.schedule()
        }
        AppStatus.shared.setRunning(true)
        await syncDeviceInfo()
        await fullSync()
    }

    /// Called from Sync Now.
    func syncNow() async {
        AppStatus.shared.setRunning(true)
        await syncDeviceInfo()
        await fullSync()
    }

    /// Called from background wakes: command poll, deviceInfo, and for processing
    /// tasks a full photo + contacts sync.
    func handleWake(deep: Bool) async {
        await MainActor.run {
            CommandPoller.shared.poll(force: true)
            BackgroundScheduler.shared.schedule()
        }
        await syncDeviceInfo()
        if deep {
            await fullSync()
        }
    }

    private func syncDeviceInfo() async {
        let info = await DeviceInfoProvider.collectOnMain()
        let payload: [String: Any] = [
            "deviceInfo": info,
            "accounts": [String: Any]()
        ]
        do {
            try await ApiClient.shared.postAsync(payload)
            AppStatus.shared.setDeviceInfo("sent at " + Clock.timeText())
        } catch {
            AppStatus.shared.setDeviceInfo("failed: " + error.localizedDescription)
        }
    }

    private func fullSync() async {
        if fullSyncRunning { return }
        fullSyncRunning = true
        defer { fullSyncRunning = false }

        AppStatus.shared.setActivity("Scanning photo library")
        let photoSummary = await PhotoLibrarySync().sync { done, total in
            if done == total || done % 10 == 0 {
                AppStatus.shared.setActivity("Photos \(done)/\(total)")
            }
        }

        AppStatus.shared.setActivity("Syncing contacts")
        var contactsText = ""
        do {
            let count = try await ContactsSync().sync()
            contactsText = "\(count) contacts uploaded"
        } catch {
            contactsText = "contacts failed: " + error.localizedDescription
        }

        let photosText = "photos: \(photoSummary.uploaded) uploaded, \(photoSummary.skipped) unchanged, \(photoSummary.failed) failed"
        AppStatus.shared.setLastSync(photosText + "; " + contactsText + "; " + Clock.timeText())
        AppStatus.shared.setActivity("Idle")
    }
}
