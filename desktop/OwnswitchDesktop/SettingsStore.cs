using System.Text.Json;

namespace OwnswitchDesktop;

public sealed class AppSettings
{
    public string PortalUrl { get; set; } = "https://opensips.vcdialler.com";
}

public static class SettingsStore
{
    private static readonly JsonSerializerOptions JsonOpts = new()
    {
        WriteIndented = true,
        PropertyNamingPolicy = JsonNamingPolicy.CamelCase,
    };

    public static string AppDataDir
    {
        get
        {
            var dir = Path.Combine(
                Environment.GetFolderPath(Environment.SpecialFolder.ApplicationData),
                "OwnswitchDesktop");
            Directory.CreateDirectory(dir);
            return dir;
        }
    }

    public static string SettingsPath => Path.Combine(AppDataDir, "settings.json");

    public static string WebViewUserDataFolder => Path.Combine(AppDataDir, "WebView2");

    public static AppSettings Load()
    {
        try
        {
            if (File.Exists(SettingsPath))
            {
                var json = File.ReadAllText(SettingsPath);
                var s = JsonSerializer.Deserialize<AppSettings>(json, JsonOpts);
                if (s != null)
                {
                    s.PortalUrl = NormalizePortalUrl(s.PortalUrl);
                    return s;
                }
            }
        }
        catch
        {
            // fall through to defaults
        }

        return new AppSettings();
    }

    public static void Save(AppSettings settings)
    {
        settings.PortalUrl = NormalizePortalUrl(settings.PortalUrl);
        Directory.CreateDirectory(AppDataDir);
        File.WriteAllText(SettingsPath, JsonSerializer.Serialize(settings, JsonOpts));
    }

    public static string NormalizePortalUrl(string? url)
    {
        var u = (url ?? "").Trim().TrimEnd('/');
        if (string.IsNullOrWhiteSpace(u))
        {
            return "https://opensips.vcdialler.com";
        }

        if (!u.StartsWith("http://", StringComparison.OrdinalIgnoreCase)
            && !u.StartsWith("https://", StringComparison.OrdinalIgnoreCase))
        {
            u = "https://" + u;
        }

        return u.TrimEnd('/');
    }

    public static Uri Combine(string portalUrl, string path)
    {
        var baseUrl = NormalizePortalUrl(portalUrl) + "/";
        var p = path.StartsWith('/') ? path[1..] : path;
        return new Uri(new Uri(baseUrl), p);
    }
}
