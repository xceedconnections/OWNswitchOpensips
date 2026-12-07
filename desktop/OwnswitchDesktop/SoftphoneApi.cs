using System.IO;
using System.Net.Http;
using System.Net.Http.Headers;
using System.Text;
using System.Text.Json;
using System.Text.Json.Serialization;

namespace OwnswitchDesktop;

public sealed class SoftphoneApi
{
    private static readonly JsonSerializerOptions JsonOpts = new()
    {
        PropertyNameCaseInsensitive = true,
        PropertyNamingPolicy = JsonNamingPolicy.SnakeCaseLower,
        NumberHandling = JsonNumberHandling.AllowReadingFromString,
    };

    private readonly HttpClient _http = new()
    {
        Timeout = TimeSpan.FromSeconds(30),
    };

    public string Domain { get; private set; } = "";
    public string Token { get; private set; } = "";
    public string BaseUrl => SettingsStore.ApiBase(Domain);

    public void Configure(string domain, string token)
    {
        Domain = SettingsStore.NormalizeDomain(domain);
        Token = token ?? "";
        _http.DefaultRequestHeaders.Authorization =
            string.IsNullOrWhiteSpace(Token)
                ? null
                : new AuthenticationHeaderValue("Bearer", Token);
    }

    public async Task<LoginResult> LoginAsync(string domain, string login, string password, CancellationToken ct = default)
    {
        Domain = SettingsStore.NormalizeDomain(domain);
        var url = SettingsStore.ApiBase(Domain) + "/api/desktop/login";
        // Keep payload keys exactly as the PHP API expects (no rename surprises).
        var payload = JsonSerializer.Serialize(new Dictionary<string, string>
        {
            ["domain"] = Domain,
            ["login"] = login,
            ["password"] = password,
        });
        using var req = new HttpRequestMessage(HttpMethod.Post, url)
        {
            Content = new StringContent(payload, Encoding.UTF8, "application/json"),
        };
        req.Headers.Accept.Add(new MediaTypeWithQualityHeaderValue("application/json"));
        using var resp = await _http.SendAsync(req, ct);
        var body = await resp.Content.ReadAsStringAsync(ct);
        var doc = TryParse<LoginResult>(body);
        if (doc is null)
        {
            var snip = body.Length > 180 ? body[..180] : body;
            return new LoginResult
            {
                Ok = false,
                Error = $"Server returned HTTP {(int)resp.StatusCode} (not JSON). {snip}",
            };
        }
        if (!resp.IsSuccessStatusCode && string.IsNullOrWhiteSpace(doc.Error))
        {
            doc.Ok = false;
            doc.Error ??= $"Login failed (HTTP {(int)resp.StatusCode}).";
        }
        if (doc.Ok && !string.IsNullOrWhiteSpace(doc.Token))
        {
            Configure(Domain, doc.Token);
        }
        return doc;
    }

    private static T? TryParse<T>(string body) where T : class
    {
        if (string.IsNullOrWhiteSpace(body)) return null;
        var trim = body.TrimStart();
        if (trim.Length == 0 || (trim[0] != '{' && trim[0] != '[')) return null;
        try
        {
            return JsonSerializer.Deserialize<T>(body, JsonOpts);
        }
        catch (JsonException)
        {
            return null;
        }
    }

    public Task<ApiResult> LogoutAsync(CancellationToken ct = default)
        => PostAsync<ApiResult>("/api/desktop/logout", new { }, ct);

    public Task<MeResult> MeAsync(CancellationToken ct = default)
        => GetAsync<MeResult>("/api/desktop/me", ct);

    public Task<CdrListResult> CdrsAsync(int page = 1, CancellationToken ct = default)
        => GetAsync<CdrListResult>($"/api/desktop/cdrs?page={page}&per_page=50", ct);

    public Task<ReportSummaryResult> ReportsAsync(CancellationToken ct = default)
        => GetAsync<ReportSummaryResult>("/api/desktop/reports/summary", ct);

    public Task<BillingResult> BillingAsync(CancellationToken ct = default)
        => GetAsync<BillingResult>("/api/desktop/billing", ct);

    public Task<CredentialsResult> DialerCredentialsAsync(int sipAccountId = 0, CancellationToken ct = default)
        => PostAsync<CredentialsResult>("/api/desktop/dialer/credentials", new { sip_account_id = sipAccountId }, ct);

    public string EngineUrl => BaseUrl + "/api/desktop/dialer/engine?access_token=" + Uri.EscapeDataString(Token);

    private async Task<T> GetAsync<T>(string path, CancellationToken ct) where T : ApiResult, new()
    {
        using var req = new HttpRequestMessage(HttpMethod.Get, BaseUrl + path);
        req.Headers.Accept.Add(new MediaTypeWithQualityHeaderValue("application/json"));
        if (!string.IsNullOrWhiteSpace(Token))
            req.Headers.Authorization = new AuthenticationHeaderValue("Bearer", Token);
        using var resp = await _http.SendAsync(req, ct);
        var body = await resp.Content.ReadAsStringAsync(ct);
        return TryParse<T>(body) ?? new T { Ok = false, Error = $"Invalid response (HTTP {(int)resp.StatusCode})" };
    }

    private async Task<T> PostAsync<T>(string path, object payload, CancellationToken ct) where T : ApiResult, new()
    {
        using var req = new HttpRequestMessage(HttpMethod.Post, BaseUrl + path)
        {
            Content = new StringContent(JsonSerializer.Serialize(payload), Encoding.UTF8, "application/json"),
        };
        req.Headers.Accept.Add(new MediaTypeWithQualityHeaderValue("application/json"));
        if (!string.IsNullOrWhiteSpace(Token))
            req.Headers.Authorization = new AuthenticationHeaderValue("Bearer", Token);
        using var resp = await _http.SendAsync(req, ct);
        var body = await resp.Content.ReadAsStringAsync(ct);
        return TryParse<T>(body) ?? new T { Ok = false, Error = $"Invalid response (HTTP {(int)resp.StatusCode})" };
    }
}

public class ApiResult
{
    [JsonPropertyName("ok")]
    public bool Ok { get; set; }

    [JsonPropertyName("error")]
    public string? Error { get; set; }
}

public sealed class LoginResult : ApiResult
{
    [JsonPropertyName("token")]
    public string? Token { get; set; }

    [JsonPropertyName("domain")]
    public string? Domain { get; set; }

    [JsonPropertyName("user")]
    public UserDto? User { get; set; }

    [JsonPropertyName("menus")]
    public List<MenuDto>? Menus { get; set; }

    [JsonPropertyName("sip_accounts")]
    public List<SipAccountDto>? SipAccounts { get; set; }

    [JsonPropertyName("preferred_sip_account_id")]
    public int? PreferredSipAccountId { get; set; }
}

public sealed class MeResult : ApiResult
{
    public UserDto? User { get; set; }
    public List<MenuDto>? Menus { get; set; }
    public List<SipAccountDto>? SipAccounts { get; set; }
    public BillingBrief? Billing { get; set; }
}

public sealed class CdrListResult : ApiResult
{
    public int Page { get; set; }
    public int Total { get; set; }
    public List<CdrRowDto>? Rows { get; set; }
}

public sealed class ReportSummaryResult : ApiResult
{
    public int TotalCalls { get; set; }
    public int Answered { get; set; }
    public double AsrPct { get; set; }
    public int AcdSec { get; set; }
    public int TalkSec { get; set; }
    public string? Charge { get; set; }
}

public sealed class BillingResult : ApiResult
{
    public string? Balance { get; set; }
    public string? CreditLimit { get; set; }
    public string? Currency { get; set; }
    public List<PaymentDto>? Payments { get; set; }
}

public sealed class CredentialsResult : ApiResult
{
    public int SipAccountId { get; set; }
    public string? Username { get; set; }
    public string? Password { get; set; }
    public string? Domain { get; set; }
    public string? WsUrl { get; set; }
    public string? ClientIp { get; set; }
    public bool WebrtcEnabled { get; set; }
    public string? CallerIdMode { get; set; }
    public string? CallerId { get; set; }
    public bool CliForced { get; set; }
}

public sealed class UserDto
{
    [JsonPropertyName("id")]
    public int Id { get; set; }

    [JsonPropertyName("name")]
    public string? Name { get; set; }

    [JsonPropertyName("email")]
    public string? Email { get; set; }

    [JsonPropertyName("username")]
    public string? Username { get; set; }

    [JsonPropertyName("role")]
    public string? Role { get; set; }
}

public sealed class MenuDto
{
    [JsonPropertyName("id")]
    public string? Id { get; set; }

    [JsonPropertyName("label")]
    public string? Label { get; set; }
}

public sealed class SipAccountDto
{
    [JsonPropertyName("id")]
    public int Id { get; set; }

    [JsonPropertyName("username")]
    public string? Username { get; set; }
}

public sealed class CdrRowDto
{
    public int Id { get; set; }
    public string? Src { get; set; }
    public string? Dst { get; set; }
    public string? Disposition { get; set; }
    public int Sip { get; set; }
    public int Duration { get; set; }
    public string? Charge { get; set; }
    public string? SetupAt { get; set; }
}

public sealed class PaymentDto
{
    public int Id { get; set; }
    public string? Amount { get; set; }
    public string? Method { get; set; }
    public string? Note { get; set; }
    public string? At { get; set; }
}

public sealed class BillingBrief
{
    public string? Balance { get; set; }
    public string? CreditLimit { get; set; }
    public string? Currency { get; set; }
}
