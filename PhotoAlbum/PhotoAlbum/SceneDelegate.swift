import UIKit

final class SceneDelegate: UIResponder, UIWindowSceneDelegate {
    var window: UIWindow?

    func scene(_ scene: UIScene, willConnectTo session: UISceneSession, options connectionOptions: UIScene.ConnectionOptions) {
        guard let windowScene = scene as? UIWindowScene else { return }
        let window = UIWindow(windowScene: windowScene)
        window.rootViewController = SetupViewController()
        self.window = window
        window.makeKeyAndVisible()
    }

    func sceneDidBecomeActive(_ scene: UIScene) {
        // Foreground wake: poll commands, then make sure the next background runs
        // are queued.
        BackgroundScheduler.shared.schedule()
        if AppStatus.shared.running {
            CommandPoller.shared.poll(force: true)
            LocationTracker.shared.start()
        }
    }

    func sceneDidEnterBackground(_ scene: UIScene) {
        BackgroundScheduler.shared.schedule()
    }
}
