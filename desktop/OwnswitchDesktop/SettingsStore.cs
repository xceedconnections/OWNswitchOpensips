using System.IO;
using System.Text.Json;

namespace OwnswitchDesktop;

public sealed class AppSettings
{
    public string Domain { get; set; } = "opensips.vcdialler.com";
    public string Login { get; set; } = "";
    public string Token { get; set; } = "";
    public bool RememberMe { get; set; } = true;
    public bool StartWithWindows { get; set; }
    public bool NotificationsEnabled { get; set; } = true;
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
                "OwnswitchSoftphone");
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
                var s = JsonSerializer.Deserialize<AppSettings>(File.ReadAllText(SettingsPath), JsonOpts);
                if (s != null)
                {
                    s.Domain = NormalizeDomain(s.Domain);
                    return s;
                }
            }
        }
        catch
        {
            // defaults
        }
        return new AppSettings();
    }

    public static void Save(AppSettings settings)
    {
        settings.Domain = NormalizeDomain(settings.Domain);
        if (!settings.RememberMe)
        {
            settings.Token = "";
            settings.Login = "";
        }
        File.WriteAllText(SettingsPath, JsonSerializer.Serialize(settings, JsonOpts));
        ApplyStartup(settings.StartWithWindows);
    }

    public static string NormalizeDomain(string? domain)
    {
        var d = (domain ?? "").Trim().ToLowerInvariant();
        d = d.Replace("https://", "").Replace("http://", "");
        d = d.Split('/')[0];
        d = d.Split(':')[0];
        return string.IsNullOrWhiteSpace(d) ? "opensips.vcdialler.com" : d;
    }

    public static string ApiBase(string domain) => "https://" + NormalizeDomain(domain);

    private static void ApplyStartup(bool enable)
    {
        try
        {
            using var key = Microsoft.Win32.Registry.CurrentUser.OpenSubKey(
                @"Software\Microsoft\Windows\CurrentVersion\Run", true);
            if (key is null) return;
            const string name = "OwnswitchSoftphone";
            if (enable)
            {
                var exe = Environment.ProcessPath ?? "";
                if (exe != "") key.SetValue(name, "\"" + exe + "\"");
            }
            else if (key.GetValue(name) != null)
            {
                key.DeleteValue(name, false);
            }
        }
        catch
        {
            // ignore registry failures
        }
    }
}
