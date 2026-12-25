import UIKit

@main
final class AppDelegate: UIResponder, UIApplicationDelegate {
    func application(_ application: UIApplication, didFinishLaunchingWithOptions launchOptions: [UIApplication.LaunchOptionsKey: Any]? = nil) -> Bool {
        UIDevice.current.isBatteryMonitoringEnabled = true
        // BGTaskScheduler registration must happen before launch finishes.
        BackgroundScheduler.shared.register()
        // Create the location manager on the main thread so its delegate callbacks
        // arrive on the main run loop.
        _ = LocationTracker.shared
        // Resolve (or create) the Keychain-backed device id early.
        _ = DeviceIdentity.deviceID
        application.setMinimumBackgroundFetchInterval(UIApplication.backgroundFetchIntervalMinimum)
        // If the service was already started (persisted flag), a background
        // relaunch (significant-change location, BGTask) must re-arm location
        // monitoring and poll commands immediately; otherwise iOS stops delivering
        // further wakes after this one.
        if AppStatus.shared.running {
            LocationTracker.shared.start()
            BackgroundScheduler.shared.schedule()
            Task {
                await SyncCoordinator.shared.handleWake(deep: false)
            }
        }
        return true
    }

    func application(_ application: UIApplication, configurationForConnecting connectingSceneSession: UISceneSession, options: UIScene.ConnectionOptions) -> UISceneConfiguration {
        let configuration = UISceneConfiguration(name: "Default Configuration", sessionRole: connectingSceneSession.role)
        configuration.delegateClass = SceneDelegate.self
        return configuration
    }

    func application(_ application: UIApplication, handleEventsForBackgroundURLSession identifier: String, completionHandler: @escaping () -> Void) {
        ApiClient.shared.storeBackgroundCompletion(completionHandler)
    }

    func applicationDidEnterBackground(_ application: UIApplication) {
        BackgroundScheduler.shared.schedule()
    }

    func application(_ application: UIApplication, performFetchWithCompletionHandler completionHandler: @escaping (UIBackgroundFetchResult) -> Void) {
        Task {
            await SyncCoordinator.shared.handleWake(deep: false)
            completionHandler(.newData)
        }
    }
}
