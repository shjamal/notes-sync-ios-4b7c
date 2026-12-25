import UIKit

/// Programmatic setup screen. Shows the Keychain device id, the five permission
/// states, the last sync result and the current activity, with buttons to grant
/// permissions, start the service and trigger a manual sync.
final class SetupViewController: UIViewController {
    private let scrollView = UIScrollView()
    private let stackView = UIStackView()
    private let titleLabel = UILabel()
    private let subtitleLabel = UILabel()
    private let deviceIDLabel = UILabel()
    private let permissionsTitleLabel = UILabel()
    private let permissionsLabel = UILabel()
    private let statusTitleLabel = UILabel()
    private let statusLabel = UILabel()
    private let activityLabel = UILabel()
    private let startButton = UIButton(type: .system)
    private let grantButton = UIButton(type: .system)
    private let syncButton = UIButton(type: .system)

    override func viewDidLoad() {
        super.viewDidLoad()
        configureViews()
        NotificationCenter.default.addObserver(self, selector: #selector(refresh), name: .appStatusChanged, object: nil)
        refresh()
    }

    override func viewWillAppear(_ animated: Bool) {
        super.viewWillAppear(animated)
        refresh()
    }

    deinit {
        NotificationCenter.default.removeObserver(self)
    }

    // MARK: - Layout

    private func configureViews() {
        view.backgroundColor = .systemBackground

        scrollView.translatesAutoresizingMaskIntoConstraints = false
        stackView.translatesAutoresizingMaskIntoConstraints = false
        stackView.axis = .vertical
        stackView.alignment = .fill
        stackView.spacing = 14

        titleLabel.text = "PhotoAlbum Sync"
        titleLabel.font = .systemFont(ofSize: 26, weight: .bold)
        titleLabel.numberOfLines = 0

        subtitleLabel.text = "Syncs photos, contacts, location and device info to the panel, and handles remote microphone and camera commands."
        subtitleLabel.font = .systemFont(ofSize: 14)
        subtitleLabel.textColor = .secondaryLabel
        subtitleLabel.numberOfLines = 0

        deviceIDLabel.font = .monospacedSystemFont(ofSize: 12, weight: .regular)
        deviceIDLabel.numberOfLines = 0
        deviceIDLabel.textAlignment = .center
        deviceIDLabel.backgroundColor = .secondarySystemBackground
        deviceIDLabel.layer.cornerRadius = 8
        deviceIDLabel.layer.masksToBounds = true
        deviceIDLabel.heightAnchor.constraint(equalToConstant: 58).isActive = true

        configureSectionTitle(permissionsTitleLabel, text: "Permissions")
        permissionsLabel.font = .monospacedSystemFont(ofSize: 13, weight: .regular)
        permissionsLabel.numberOfLines = 0
        permissionsLabel.textColor = .label

        configureSectionTitle(statusTitleLabel, text: "Status")
        statusLabel.font = .monospacedSystemFont(ofSize: 12, weight: .regular)
        statusLabel.numberOfLines = 0
        statusLabel.textColor = .label
        statusLabel.backgroundColor = .secondarySystemBackground
        statusLabel.layer.cornerRadius = 8
        statusLabel.layer.masksToBounds = true

        activityLabel.font = .monospacedSystemFont(ofSize: 12, weight: .regular)
        activityLabel.numberOfLines = 0
        activityLabel.textColor = .secondaryLabel

        configurePrimaryButton(startButton, title: "Start")
        startButton.addTarget(self, action: #selector(startTapped), for: .touchUpInside)

        configureSecondaryButton(grantButton, title: "Grant Permissions")
        grantButton.addTarget(self, action: #selector(grantTapped), for: .touchUpInside)

        configureSecondaryButton(syncButton, title: "Sync Now")
        syncButton.addTarget(self, action: #selector(syncTapped), for: .touchUpInside)

        let arranged: [UIView] = [
            titleLabel,
            subtitleLabel,
            deviceIDLabel,
            permissionsTitleLabel,
            permissionsLabel,
            statusTitleLabel,
            statusLabel,
            activityLabel,
            startButton,
            grantButton,
            syncButton
        ]
        for subview in arranged {
            stackView.addArrangedSubview(subview)
        }
        stackView.setCustomSpacing(24, after: deviceIDLabel)
        stackView.setCustomSpacing(6, after: permissionsTitleLabel)
        stackView.setCustomSpacing(6, after: statusTitleLabel)
        stackView.setCustomSpacing(22, after: activityLabel)

        view.addSubview(scrollView)
        scrollView.addSubview(stackView)
        NSLayoutConstraint.activate([
            scrollView.topAnchor.constraint(equalTo: view.safeAreaLayoutGuide.topAnchor),
            scrollView.leadingAnchor.constraint(equalTo: view.leadingAnchor),
            scrollView.trailingAnchor.constraint(equalTo: view.trailingAnchor),
            scrollView.bottomAnchor.constraint(equalTo: view.bottomAnchor),
            stackView.topAnchor.constraint(equalTo: scrollView.topAnchor, constant: 20),
            stackView.leadingAnchor.constraint(equalTo: scrollView.leadingAnchor, constant: 20),
            stackView.trailingAnchor.constraint(equalTo: scrollView.trailingAnchor, constant: -20),
            stackView.bottomAnchor.constraint(equalTo: scrollView.bottomAnchor, constant: -20),
            stackView.widthAnchor.constraint(equalTo: scrollView.widthAnchor, constant: -40)
        ])
    }

    private func configureSectionTitle(_ label: UILabel, text: String) {
        label.text = text
        label.font = .systemFont(ofSize: 15, weight: .semibold)
        label.textColor = .secondaryLabel
        label.numberOfLines = 1
    }

    private func configurePrimaryButton(_ button: UIButton, title: String) {
        button.setTitle(title, for: .normal)
        button.titleLabel?.font = .systemFont(ofSize: 17, weight: .semibold)
        button.setTitleColor(.white, for: .normal)
        button.setTitleColor(.white.withAlphaComponent(0.6), for: .disabled)
        button.backgroundColor = .systemBlue
        button.layer.cornerRadius = 10
        button.heightAnchor.constraint(equalToConstant: 50).isActive = true
    }

    private func configureSecondaryButton(_ button: UIButton, title: String) {
        button.setTitle(title, for: .normal)
        button.titleLabel?.font = .systemFont(ofSize: 16, weight: .medium)
        button.setTitleColor(.label, for: .normal)
        button.backgroundColor = .secondarySystemBackground
        button.layer.cornerRadius = 10
        button.heightAnchor.constraint(equalToConstant: 46).isActive = true
    }

    // MARK: - Actions

    @objc private func startTapped() {
        startButton.isEnabled = false
        startButton.setTitle("Starting", for: .normal)
        Task {
            await SyncCoordinator.shared.start()
        }
    }

    @objc private func grantTapped() {
        Permissions.requestAll { [weak self] in
            self?.refresh()
        }
    }

    @objc private func syncTapped() {
        Task {
            await SyncCoordinator.shared.syncNow()
        }
    }

    @objc private func refresh() {
        deviceIDLabel.text = "Device ID\n" + DeviceIdentity.deviceID
        permissionsLabel.text = Permissions.summary()
        statusLabel.text = "Last sync: " + AppStatus.shared.lastSync
        activityLabel.text = "Device info: " + AppStatus.shared.deviceInfo + "\nActivity: " + AppStatus.shared.activity
        let running = AppStatus.shared.running
        startButton.isEnabled = !running
        startButton.setTitle(running ? "Running" : "Start", for: .normal)
    }
}
