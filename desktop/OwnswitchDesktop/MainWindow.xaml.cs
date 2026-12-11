using System.IO;
using System.Text.Json;
using System.Windows;
using System.Windows.Controls;
using System.Windows.Input;
using Microsoft.Web.WebView2.Core;
using Application = System.Windows.Application;
using Button = System.Windows.Controls.Button;
using MessageBox = System.Windows.MessageBox;
using ToolTipIcon = System.Windows.Forms.ToolTipIcon;

namespace OwnswitchDesktop;

public partial class MainWindow : Window
{
    private readonly List<MenuDto> _menus;
    private readonly List<SipAccountDto> _accounts;
    private readonly UserDto _user;
    private NotificationService? _notify;
    private bool _engineReady;
    private bool _muted;
    private string _active = "dialer";
    private static readonly JsonSerializerOptions JsonOpts = new() { PropertyNameCaseInsensitive = true };

    public MainWindow(List<MenuDto> menus, List<SipAccountDto> accounts, UserDto user)
    {
        InitializeComponent();
        _menus = menus;
        _accounts = accounts;
        _user = user;
        UserLabel.Text = string.IsNullOrWhiteSpace(user.Name) ? (user.Email ?? "User") : user.Name!;
        RoleLabel.Text = user.Role ?? "";
        BuildNav();
        SipAccountBox.ItemsSource = _accounts.Select(a => a.Username).ToList();
        if (_accounts.Count > 0) SipAccountBox.SelectedIndex = 0;
        SettingsDomain.Text = App.Settings.Domain;
        NotifyCheck.IsChecked = App.Settings.NotificationsEnabled;
        StartupCheck.IsChecked = App.Settings.StartWithWindows;
        Loaded += async (_, _) =>
        {
            _notify = new NotificationService(this);
            await InitEngineAsync();
            await RefreshMeAsync();
            NavigateTo(_menus.FirstOrDefault()?.Id ?? "dialer");
        };
        Closed += (_, _) => _notify?.Dispose();
    }

    public void NavigateTo(string id)
    {
        _active = id;
        DialerPage.Visibility = id == "dialer" ? Visibility.Visible : Visibility.Collapsed;
        CdrPage.Visibility = id == "cdr" ? Visibility.Visible : Visibility.Collapsed;
        ReportsPage.Visibility = id == "reports" ? Visibility.Visible : Visibility.Collapsed;
        BillingPage.Visibility = id == "billing" ? Visibility.Visible : Visibility.Collapsed;
        SettingsPage.Visibility = id == "settings" ? Visibility.Visible : Visibility.Collapsed;
        _ = id switch
        {
            "cdr" => LoadCdrsAsync(),
            "reports" => LoadReportsAsync(),
            "billing" => LoadBillingAsync(),
            "dialer" => LoadHistoryAsync(),
            _ => Task.CompletedTask
        };
    }

    private void BuildNav()
    {
        NavPanel.Children.Clear();
        var ids = _menus.Select(m => m.Id).Where(x => !string.IsNullOrWhiteSpace(x)).ToHashSet(StringComparer.OrdinalIgnoreCase);
        if (ids.Count == 0)
        {
            ids = new HashSet<string>(StringComparer.OrdinalIgnoreCase) { "dialer", "cdr", "reports", "billing", "settings" };
        }
        foreach (var (id, label) in new (string, string)[]
                 {
                     ("dialer", "Dialer"), ("cdr", "CDR"), ("reports", "Reports"),
                     ("billing", "Billing"), ("settings", "Settings")
                 })
        {
            if (!ids.Contains(id)) continue;
            var btn = new Button { Content = label, Style = (Style)FindResource("NavButton"), Tag = id };
            btn.Click += (_, _) => NavigateTo(id);
            NavPanel.Children.Add(btn);
        }
    }

    private async Task InitEngineAsync()
    {
        try
        {
            Directory.CreateDirectory(SettingsStore.WebViewUserDataFolder);
            var env = await CoreWebView2Environment.CreateAsync(null, SettingsStore.WebViewUserDataFolder);
            await EngineView.EnsureCoreWebView2Async(env);
            var core = EngineView.CoreWebView2;
            core.Settings.AreDefaultContextMenusEnabled = false;
            core.Settings.AreDevToolsEnabled = false;
            core.PermissionRequested += (_, e) =>
            {
                if (e.PermissionKind is CoreWebView2PermissionKind.Microphone or CoreWebView2PermissionKind.Camera)
                {
                    e.State = CoreWebView2PermissionState.Allow;
                    e.Handled = true;
                }
            };
            core.WebMessageReceived += Engine_WebMessageReceived;
            core.Navigate(App.Api.EngineUrl);
        }
        catch (Exception ex)
        {
            CallStatus.Text = "Engine failed: " + ex.Message;
            _notify?.Notify("ON Switch", "WebView2 engine failed to start. Install Edge WebView2 Runtime.", ToolTipIcon.Error);
        }
    }

    private async Task StartSipAsync()
    {
        if (!_engineReady) return;
        var id = SelectedSipId();
        var cred = await App.Api.DialerCredentialsAsync(id);
        if (!cred.Ok)
        {
            CallStatus.Text = cred.Error ?? "No SIP credentials";
            return;
        }
        await EngineView.CoreWebView2.ExecuteScriptAsync(
            "window.ownswitchEngine && window.ownswitchEngine.startUa(" +
            JsonSerializer.Serialize(new
            {
                username = cred.Username,
                password = cred.Password,
                domain = cred.Domain,
                ws_url = cred.WsUrl,
                client_ip = cred.ClientIp,
                webrtc_enabled = cred.WebrtcEnabled,
                caller_id = cred.CallerId,
                cli_forced = cred.CliForced
            }) + ")");
        // Also via postMessage
        PostEngine(new { cmd = "start", credentials = new
        {
            username = cred.Username,
            password = cred.Password,
            domain = cred.Domain,
            ws_url = cred.WsUrl,
            client_ip = cred.ClientIp,
            webrtc_enabled = cred.WebrtcEnabled,
            caller_id = cred.CallerId,
            cli_forced = cred.CliForced
        }});
    }

    private void Engine_WebMessageReceived(object? sender, CoreWebView2WebMessageReceivedEventArgs e)
    {
        try
        {
            var json = e.TryGetWebMessageAsString();
            using var doc = JsonDocument.Parse(json);
            var root = doc.RootElement;
            var type = root.TryGetProperty("type", out var t) ? t.GetString() : "";
            Dispatcher.Invoke(() =>
            {
                switch (type)
                {
                    case "ready":
                        _engineReady = true;
                        _ = StartSipAsync();
                        break;
                    case "status":
                        var label = root.TryGetProperty("label", out var l) ? l.GetString() : "";
                        var state = root.TryGetProperty("state", out var s) ? s.GetString() : "";
                        CallStatus.Text = label ?? state ?? "";
                        RegStatus.Text = label ?? state ?? "";
                        break;
                    case "incoming":
                        var from = root.TryGetProperty("from", out var f) ? f.GetString() : "unknown";
                        _notify?.Notify("Incoming call", "From " + from, ToolTipIcon.Info);
                        _notify?.ShowMain();
                        NavigateTo("dialer");
                        break;
                    case "notify":
                        var title = root.TryGetProperty("title", out var ti) ? ti.GetString() : "ON Switch";
                        var msg = root.TryGetProperty("message", out var m) ? m.GetString() : "";
                        _notify?.Notify(title ?? "ON Switch", msg ?? "", ToolTipIcon.Info);
                        break;
                    case "error":
                        var err = root.TryGetProperty("message", out var em) ? em.GetString() : "Error";
                        CallStatus.Text = err;
                        break;
                    case "callEnded":
                        CallStatus.Text = "Registered";
                        break;
                }
            });
        }
        catch
        {
            // ignore malformed
        }
    }

    private void PostEngine(object msg)
    {
        if (EngineView.CoreWebView2 is null) return;
        EngineView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(msg));
    }

    private int SelectedSipId()
    {
        if (SipAccountBox.SelectedIndex < 0 || SipAccountBox.SelectedIndex >= _accounts.Count) return 0;
        return _accounts[SipAccountBox.SelectedIndex].Id;
    }

    private void Pad_Click(object sender, RoutedEventArgs e)
    {
        if (sender is Button b) NumberBox.Text += b.Content?.ToString() ?? "";
    }

    private void Call_Click(object sender, RoutedEventArgs e)
    {
        var n = NumberBox.Text.Trim();
        if (n == "") return;
        PostEngine(new { cmd = "dial", number = n });
    }

    private void Hangup_Click(object sender, RoutedEventArgs e) => PostEngine(new { cmd = "hangup" });
    private void Answer_Click(object sender, RoutedEventArgs e) => PostEngine(new { cmd = "answer" });

    private void Mute_Click(object sender, RoutedEventArgs e)
    {
        _muted = !_muted;
        MuteBtn.Content = _muted ? "Unmute" : "Mute";
        PostEngine(new { cmd = "mute", on = _muted });
    }

    private void History_DoubleClick(object sender, MouseButtonEventArgs e)
    {
        if (HistoryList.SelectedItem is string s)
        {
            NumberBox.Text = s;
            Call_Click(sender, e);
        }
    }

    private async Task RefreshMeAsync()
    {
        try
        {
            var me = await App.Api.MeAsync();
            if (me.Ok && me.Billing != null)
            {
                BalanceLabel.Text = $"Balance {me.Billing.Balance} {me.Billing.Currency}";
            }
        }
        catch { /* ignore */ }
    }

    private async Task LoadCdrsAsync()
    {
        try
        {
            var res = await App.Api.CdrsAsync();
            if (res.Ok) CdrGrid.ItemsSource = res.Rows;
        }
        catch (Exception ex)
        {
            MessageBox.Show(this, ex.Message, "CDR");
        }
    }

    private async Task LoadReportsAsync()
    {
        try
        {
            var res = await App.Api.ReportsAsync();
            if (!res.Ok) return;
            StatTotal.Text = res.TotalCalls.ToString();
            StatAnswered.Text = res.Answered.ToString();
            StatAsr.Text = res.AsrPct.ToString("0.0");
            StatAcd.Text = res.AcdSec.ToString();
        }
        catch { /* ignore */ }
    }

    private async Task LoadBillingAsync()
    {
        try
        {
            var res = await App.Api.BillingAsync();
            if (!res.Ok) return;
            BillingBalance.Text = $"Balance: {res.Balance} {res.Currency}";
            BillingCredit.Text = $"Credit limit: {res.CreditLimit}";
            PaymentsGrid.ItemsSource = res.Payments;
        }
        catch { /* ignore */ }
    }

    private async Task LoadHistoryAsync()
    {
        try
        {
            // reuse CDR destinations as recent list until dedicated history call wired from engine start
            var res = await App.Api.CdrsAsync(1);
            if (!res.Ok || res.Rows is null) return;
            HistoryList.ItemsSource = res.Rows
                .Select(r => r.Dst)
                .Where(d => !string.IsNullOrWhiteSpace(d))
                .Distinct()
                .Take(40)
                .ToList();
        }
        catch { /* ignore */ }
    }

    private void SaveSettings_Click(object sender, RoutedEventArgs e)
    {
        App.Settings.NotificationsEnabled = NotifyCheck.IsChecked == true;
        App.Settings.StartWithWindows = StartupCheck.IsChecked == true;
        App.SaveSettings();
        _notify?.Notify("Settings", "Saved.", ToolTipIcon.Info);
    }

    private async void SignOut_Click(object sender, RoutedEventArgs e)
    {
        try { await App.Api.LogoutAsync(); } catch { /* ignore */ }
        App.Settings.Token = "";
        App.SaveSettings();
        _notify?.Dispose();
        var login = new LoginWindow();
        Application.Current.MainWindow = login;
        login.Show();
        Close();
    }
}
