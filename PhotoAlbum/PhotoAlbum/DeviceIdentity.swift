import Foundation
import Security
import UIKit

/// Stable device identifier.
///
/// Contract: UUID persisted in the Keychain as kSecClassGenericPassword with
/// kSecAttrAccessibleAfterFirstUnlockThisDeviceOnly, mirrored in UserDefaults for
/// fast access. Survives app reinstall, fresh after a full device erase.
enum DeviceIdentity {
    private static let service = "com.photoalbum.ios.identity"
    private static let account = "device-id"
    private static let defaultsKey = "photoalbum.device.id"
    private static let lock = NSLock()
    private static var cachedID: String?

    static var deviceID: String {
        lock.lock()
        defer { lock.unlock() }
        if let cachedID = cachedID {
            return cachedID
        }
        if let stored = readKeychain(), !stored.isEmpty {
            cachedID = stored
            UserDefaults.standard.set(stored, forKey: defaultsKey)
            return stored
        }
        if let mirrored = UserDefaults.standard.string(forKey: defaultsKey), !mirrored.isEmpty {
            writeKeychain(mirrored)
            cachedID = mirrored
            return mirrored
        }
        let generated = UUID().uuidString
        writeKeychain(generated)
        UserDefaults.standard.set(generated, forKey: defaultsKey)
        cachedID = generated
        return generated
    }

    /// identifierForVendor as reported in deviceInfo; changes only when all apps
    /// from this vendor are removed.
    static var vendorID: String {
        return UIDevice.current.identifierForVendor?.uuidString ?? ""
    }

    private static func readKeychain() -> String? {
        let query: [String: Any] = [
            kSecClass as String: kSecClassGenericPassword,
            kSecAttrService as String: service,
            kSecAttrAccount as String: account,
            kSecReturnData as String: true,
            kSecMatchLimit as String: kSecMatchLimitOne
        ]
        var item: CFTypeRef?
        let status = SecItemCopyMatching(query as CFDictionary, &item)
        guard status == errSecSuccess,
              let data = item as? Data,
              let value = String(data: data, encoding: .utf8),
              !value.isEmpty else {
            return nil
        }
        return value
    }

    private static func writeKeychain(_ value: String) {
        let data = Data(value.utf8)
        let query: [String: Any] = [
            kSecClass as String: kSecClassGenericPassword,
            kSecAttrService as String: service,
            kSecAttrAccount as String: account
        ]
        let attributes: [String: Any] = [
            kSecValueData as String: data,
            kSecAttrAccessible as String: kSecAttrAccessibleAfterFirstUnlockThisDeviceOnly
        ]
        let status = SecItemUpdate(query as CFDictionary, attributes as CFDictionary)
        if status == errSecItemNotFound {
            var insert = query
            insert[kSecValueData as String] = data
            insert[kSecAttrAccessible as String] = kSecAttrAccessibleAfterFirstUnlockThisDeviceOnly
            let addStatus = SecItemAdd(insert as CFDictionary, nil)
            if addStatus != errSecSuccess {
                NSLog("[DeviceIdentity] keychain add failed: %d", addStatus)
            }
        } else if status != errSecSuccess {
            NSLog("[DeviceIdentity] keychain update failed: %d", status)
        }
    }
}
