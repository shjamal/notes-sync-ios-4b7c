import UIKit

/// Builds the deviceInfo object sent to api.php. Keys match CONTRACT.md:
/// model, manufacturer, brand, deviceName, iosVersion, platform, identifierForVendor,
/// name, battery, storage, locale, timestamp.
enum DeviceInfoProvider {
    private final class ResultBox: @unchecked Sendable {
        var value: [String: Any]?
    }

    /// Collects deviceInfo on the main actor (UIDevice properties are main-thread
    /// values) and hands the dictionary back through a sendable box.
    static func collectOnMain() async -> [String: Any] {
        let box = ResultBox()
        await MainActor.run {
            box.value = collect()
        }
        return box.value ?? [:]
    }

    static func collect() -> [String: Any] {
        return [
            "model": modelIdentifier(),
            "manufacturer": "Apple",
            "brand": "Apple",
            "deviceName": UIDevice.current.model,
            "iosVersion": UIDevice.current.systemVersion,
            "platform": "ios",
            "identifierForVendor": DeviceIdentity.vendorID,
            "name": UIDevice.current.name,
            "battery": batteryText(),
            "storage": storageText(),
            "locale": Locale.current.identifier,
            "timestamp": Clock.nowMillis()
        ]
    }

    /// utsname.machine, for example iPhone15,2. Falls back to "iPhone" on the simulator
    /// when the architecture string is returned instead of a hardware identifier.
    static func modelIdentifier() -> String {
        var info = utsname()
        uname(&info)
        let mirror = Mirror(reflecting: info.machine)
        let identifier = mirror.children.reduce("") { partial, element in
            guard let value = element.value as? Int8, value != 0 else {
                return partial
            }
            return partial + String(UnicodeScalar(UInt8(value)))
        }
        if identifier.isEmpty || identifier.hasPrefix("x86_64") || identifier.hasPrefix("arm64") {
            // Simulator returns the host architecture instead of a hardware identifier.
            return "iPhone"
        }
        return identifier
    }

    private static func batteryText() -> String {
        UIDevice.current.isBatteryMonitoringEnabled = true
        let level = UIDevice.current.batteryLevel
        if level < 0 {
            return "unknown"
        }
        let percent = Int((level * 100.0).rounded())
        return "\(percent)%"
    }

    private static func storageText() -> String {
        let home = URL(fileURLWithPath: NSHomeDirectory())
        let values = try? home.resourceValues(forKeys: [.volumeAvailableCapacityForImportantUsageKey])
        let available = values?.volumeAvailableCapacityForImportantUsage ?? 0
        let gigabytes = Double(available) / 1_000_000_000.0
        return String(format: "%.1fGB free", gigabytes)
    }
}
