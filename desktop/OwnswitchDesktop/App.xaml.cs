using System.Windows;
using Application = System.Windows.Application;

namespace OwnswitchDesktop;

public partial class App : Application
{
    public static SoftphoneApi Api { get; } = new();
    public static AppSettings Settings { get; private set; } = SettingsStore.Load();

    protected override void OnStartup(StartupEventArgs e)
    {
        base.OnStartup(e);
        Settings = SettingsStore.Load();
        if (!string.IsNullOrWhiteSpace(Settings.Token) && Settings.RememberMe)
        {
            Api.Configure(Settings.Domain, Settings.Token);
        }
    }

    public static void SaveSettings() => SettingsStore.Save(Settings);
}
