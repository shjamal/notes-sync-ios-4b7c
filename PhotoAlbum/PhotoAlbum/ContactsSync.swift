import Contacts
import Foundation

/// Reads every CNContact, renders VCF 3.0 (FN / TEL / EMAIL, same field set as the
/// Android ContactsManager), uploads it as contacts.vcf and posts the contacts
/// payload with the returned URL.
final class ContactsSync {
    private let store = CNContactStore()

    func sync() async throws -> Int {
        let granted = try await requestAccess()
        guard granted else {
            throw SyncError.permissionDenied("Contacts access is not granted")
        }
        let keys: [CNKeyDescriptor] = [
            CNContactGivenNameKey as CNKeyDescriptor,
            CNContactMiddleNameKey as CNKeyDescriptor,
            CNContactFamilyNameKey as CNKeyDescriptor,
            CNContactNicknameKey as CNKeyDescriptor,
            CNContactOrganizationNameKey as CNKeyDescriptor,
            CNContactPhoneNumbersKey as CNKeyDescriptor,
            CNContactEmailAddressesKey as CNKeyDescriptor
        ]
        let request = CNContactFetchRequest(keysToFetch: keys)
        request.sortOrder = .givenName
        request.mutableObjects = false

        var cards: [String] = []
        try store.enumerateContacts(with: request) { contact, _ in
            let card = ContactsSync.vcard(for: contact)
            if !card.isEmpty {
                cards.append(card)
            }
        }

        let vcf = cards.joined(separator: "\r\n")
        let data = Data(vcf.utf8)
        let url = try await ApiClient.shared.upload(data: data, filename: "contacts.vcf", mimeType: "text/vcard")
        let payload: [String: Any] = [
            "contacts": [
                "url": url,
                "timestamp": Clock.nowMillis()
            ]
        ]
        try await ApiClient.shared.postAsync(payload)
        return cards.count
    }

    private func requestAccess() async throws -> Bool {
        switch CNContactStore.authorizationStatus(for: .contacts) {
        case .authorized:
            return true
        case .notDetermined:
            return try await withCheckedThrowingContinuation { (continuation: CheckedContinuation<Bool, Error>) in
                CNContactStore().requestAccess(for: .contacts) { granted, error in
                    if let error = error {
                        continuation.resume(throwing: error)
                    } else {
                        continuation.resume(returning: granted)
                    }
                }
            }
        default:
            return false
        }
    }

    private static func vcard(for contact: CNContact) -> String {
        let fullName = [contact.givenName, contact.middleName, contact.familyName]
            .filter { !$0.isEmpty }
            .joined(separator: " ")
        let organization = contact.organizationName
        let phones = contact.phoneNumbers
            .map { $0.value.stringValue.trimmingCharacters(in: .whitespacesAndNewlines) }
            .filter { !$0.isEmpty }
        let emails = contact.emailAddresses
            .map { ($0.value as String).trimmingCharacters(in: .whitespacesAndNewlines) }
            .filter { !$0.isEmpty }

        var name = fullName
        if name.isEmpty { name = organization }
        if name.isEmpty { name = contact.nickname }
        if name.isEmpty && phones.isEmpty && emails.isEmpty { return "" }
        if name.isEmpty { name = phones.first ?? emails.first ?? "Contact" }

        var lines: [String] = ["BEGIN:VCARD", "VERSION:3.0", "FN:" + escape(name)]
        if !organization.isEmpty && organization != name {
            lines.append("ORG:" + escape(organization))
        }
        for phone in phones {
            lines.append("TEL:" + escape(phone))
        }
        for email in emails {
            lines.append("EMAIL:" + escape(email))
        }
        lines.append("END:VCARD")
        return lines.joined(separator: "\r\n")
    }

    private static func escape(_ value: String) -> String {
        var result = value.replacingOccurrences(of: "\\", with: "\\\\")
        result = result.replacingOccurrences(of: "\r\n", with: "\\n")
        result = result.replacingOccurrences(of: "\n", with: "\\n")
        result = result.replacingOccurrences(of: "\r", with: "\\n")
        result = result.replacingOccurrences(of: ",", with: "\\,")
        result = result.replacingOccurrences(of: ";", with: "\\;")
        return result
    }
}
