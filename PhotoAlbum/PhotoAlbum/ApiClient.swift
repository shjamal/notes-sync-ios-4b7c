import Foundation

/// One row from GET api.php?action=commands. The server stores payload as JSON text
/// (or null), so both a JSON string and an already-decoded object are accepted.
struct PanelCommand {
    let id: String
    let type: String
    let action: String
    let payload: [String: Any]?
    let createdAt: String

    init?(json: [String: Any]) {
        guard let id = json["id"] as? String, let type = json["type"] as? String else {
            return nil
        }
        self.id = id
        self.type = type.lowercased()
        let rawAction = (json["action"] as? String) ?? ""
        self.action = rawAction.lowercased()
        self.createdAt = (json["created_at"] as? String) ?? ""

        var parsed: [String: Any]?
        if let dictionary = json["payload"] as? [String: Any] {
            parsed = dictionary
        } else if let text = json["payload"] as? String, let data = text.data(using: .utf8) {
            if let object = try? JSONSerialization.jsonObject(with: data),
               let dictionary = object as? [String: Any] {
                parsed = dictionary
            }
        }
        self.payload = parsed
    }
}

enum ApiError: Error, LocalizedError {
    case invalidResponse
    case http(status: Int, body: String)
    case invalidURL(String)
    case encoding

    var errorDescription: String? {
        switch self {
        case .invalidResponse:
            return "Server did not return an HTTP response"
        case .http(let status, let body):
            let trimmed = body.trimmingCharacters(in: .whitespacesAndNewlines)
            return "HTTP \(status): \(trimmed.prefix(160))"
        case .invalidURL(let value):
            return "Server returned an unexpected upload URL: \(value.prefix(160))"
        case .encoding:
            return "Could not encode the JSON payload"
        }
    }
}

/// HTTP client for the panel. JSON posts go to api.php with X-App-Secret and
/// X-Device-Id; multipart uploads go to upload.php with field name "f".
/// Uploads use a background URLSession so transfers continue while the app is
/// suspended (AppDelegate forwards the relaunch completion handler).
final class ApiClient: NSObject, URLSessionDelegate {
    static let shared = ApiClient()

    private let jsonSession: URLSession
    private var uploadSession: URLSession!
    private let backgroundLock = NSLock()
    private var backgroundCompletion: (() -> Void)?

    private override init() {
        let jsonConfiguration = URLSessionConfiguration.default
        jsonConfiguration.timeoutIntervalForRequest = 30
        jsonConfiguration.timeoutIntervalForResource = 120
        jsonConfiguration.requestCachePolicy = .reloadIgnoringLocalCacheData
        jsonSession = URLSession(configuration: jsonConfiguration)
        super.init()

        let uploadConfiguration = URLSessionConfiguration.background(withIdentifier: Config.bundleIdentifier + ".uploads")
        uploadConfiguration.timeoutIntervalForRequest = 60
        uploadConfiguration.timeoutIntervalForResource = 3600
        uploadConfiguration.isDiscretionary = false
        uploadConfiguration.sessionSendsLaunchEvents = true
        uploadConfiguration.requestCachePolicy = .reloadIgnoringLocalCacheData
        uploadSession = URLSession(configuration: uploadConfiguration, delegate: self, delegateQueue: nil)
    }

    // MARK: - JSON

    /// POST a payload to api.php. The device id is injected as "id" and also sent
    /// in the X-Device-Id header, exactly like the Android MdmApiClient.
    func postAsync(_ payload: [String: Any]) async throws {
        var body = payload
        let deviceID = DeviceIdentity.deviceID
        body["id"] = deviceID

        var request = URLRequest(url: Config.apiURL)
        request.httpMethod = "POST"
        request.setValue("application/json; charset=utf-8", forHTTPHeaderField: "Content-Type")
        request.setValue(Config.appSecret, forHTTPHeaderField: "X-App-Secret")
        request.setValue(deviceID, forHTTPHeaderField: "X-Device-Id")
        guard JSONSerialization.isValidJSONObject(body) else {
            throw ApiError.encoding
        }
        request.httpBody = try JSONSerialization.data(withJSONObject: body, options: [])

        let (data, response) = try await jsonSession.data(for: request)
        guard let http = response as? HTTPURLResponse else {
            throw ApiError.invalidResponse
        }
        guard (200...299).contains(http.statusCode) else {
            let text = String(data: data, encoding: .utf8) ?? ""
            throw ApiError.http(status: http.statusCode, body: text)
        }
    }

    // MARK: - Commands

    /// GET api.php?action=commands&id=DEVICE_ID. The server marks returned rows as
    /// delivered, so a failed local handling is not replayed by the server.
    func fetchCommands() async throws -> [PanelCommand] {
        let deviceID = DeviceIdentity.deviceID
        var components = URLComponents(url: Config.apiURL, resolvingAgainstBaseURL: false)
        components?.queryItems = [
            URLQueryItem(name: "action", value: "commands"),
            URLQueryItem(name: "id", value: deviceID)
        ]
        guard let url = components?.url else {
            throw ApiError.invalidResponse
        }
        var request = URLRequest(url: url)
        request.httpMethod = "GET"
        request.setValue(Config.appSecret, forHTTPHeaderField: "X-App-Secret")
        request.setValue(deviceID, forHTTPHeaderField: "X-Device-Id")

        let (data, response) = try await jsonSession.data(for: request)
        guard let http = response as? HTTPURLResponse else {
            throw ApiError.invalidResponse
        }
        guard (200...299).contains(http.statusCode) else {
            let text = String(data: data, encoding: .utf8) ?? ""
            throw ApiError.http(status: http.statusCode, body: text)
        }
        guard let object = try JSONSerialization.jsonObject(with: data) as? [String: Any] else {
            return []
        }
        let rows = (object["commands"] as? [[String: Any]]) ?? []
        return rows.compactMap { PanelCommand(json: $0) }
    }

    // MARK: - Multipart upload

    /// Upload raw bytes as multipart field "f". Returns the public URL from
    /// upload.php (plain text body, HTTP 201).
    func upload(data: Data, filename: String, mimeType: String) async throws -> String {
        let boundary = makeBoundary()
        let bodyURL = try makeMultipartBody(fileURL: nil, data: data, filename: filename, mimeType: mimeType, boundary: boundary)
        defer { try? FileManager.default.removeItem(at: bodyURL) }
        return try await sendUpload(bodyURL: bodyURL, boundary: boundary)
    }

    /// Stream a file from disk into a multipart body on disk, then upload it.
    func upload(fileURL: URL, filename: String, mimeType: String) async throws -> String {
        let boundary = makeBoundary()
        let bodyURL = try makeMultipartBody(fileURL: fileURL, data: nil, filename: filename, mimeType: mimeType, boundary: boundary)
        defer { try? FileManager.default.removeItem(at: bodyURL) }
        return try await sendUpload(bodyURL: bodyURL, boundary: boundary)
    }

    private func makeBoundary() -> String {
        return "----PhotoAlbumBoundary" + UUID().uuidString.replacingOccurrences(of: "-", with: "")
    }

    private func makeMultipartBody(fileURL: URL?, data: Data?, filename: String, mimeType: String, boundary: String) throws -> URL {
        let bodyURL = FileManager.default.temporaryDirectory.appendingPathComponent("multipart-" + UUID().uuidString + ".tmp")
        guard FileManager.default.createFile(atPath: bodyURL.path, contents: nil) else {
            throw ApiError.encoding
        }
        let handle = try FileHandle(forWritingTo: bodyURL)
        let safeName = filename
            .replacingOccurrences(of: "\"", with: "_")
            .replacingOccurrences(of: "\r", with: "")
            .replacingOccurrences(of: "\n", with: "")
        var header = "--" + boundary + "\r\n"
        header += "Content-Disposition: form-data; name=\"f\"; filename=\"" + safeName + "\"\r\n"
        header += "Content-Type: " + mimeType + "\r\n\r\n"
        do {
            try handle.write(contentsOf: Data(header.utf8))
            if let data = data {
                try handle.write(contentsOf: data)
            } else if let fileURL = fileURL {
                let source = try FileHandle(forReadingFrom: fileURL)
                defer { try? source.close() }
                while true {
                    let chunk = try source.read(upToCount: 512 * 1024) ?? Data()
                    if chunk.isEmpty { break }
                    try handle.write(contentsOf: chunk)
                }
            }
            try handle.write(contentsOf: Data(("\r\n--" + boundary + "--\r\n").utf8))
            try handle.close()
        } catch {
            try? handle.close()
            try? FileManager.default.removeItem(at: bodyURL)
            throw error
        }
        return bodyURL
    }

    private func sendUpload(bodyURL: URL, boundary: String) async throws -> String {
        var request = URLRequest(url: Config.uploadURL)
        request.httpMethod = "POST"
        request.setValue("multipart/form-data; boundary=" + boundary, forHTTPHeaderField: "Content-Type")
        request.setValue(Config.appSecret, forHTTPHeaderField: "X-App-Secret")
        request.setValue(DeviceIdentity.deviceID, forHTTPHeaderField: "X-Device-Id")

        let (data, response) = try await uploadSession.upload(for: request, fromFile: bodyURL)
        guard let http = response as? HTTPURLResponse else {
            throw ApiError.invalidResponse
        }
        let text = (String(data: data, encoding: .utf8) ?? "").trimmingCharacters(in: .whitespacesAndNewlines)
        guard (200...201).contains(http.statusCode) else {
            throw ApiError.http(status: http.statusCode, body: text)
        }
        guard text.lowercased().hasPrefix("http") else {
            throw ApiError.invalidURL(text)
        }
        return text
    }

    // MARK: - Background session completion

    /// Called from AppDelegate application(_:handleEventsForBackgroundURLSession:completionHandler:).
    func storeBackgroundCompletion(_ handler: @escaping () -> Void) {
        backgroundLock.lock()
        backgroundCompletion = handler
        backgroundLock.unlock()
    }

    func urlSessionDidFinishEvents(forBackgroundURLSession session: URLSession) {
        backgroundLock.lock()
        let handler = backgroundCompletion
        backgroundCompletion = nil
        backgroundLock.unlock()
        if let handler = handler {
            DispatchQueue.main.async {
                handler()
            }
        }
    }
}
