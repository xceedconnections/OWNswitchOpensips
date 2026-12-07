using Microsoft.Web.WebView2.Core;
using Microsoft.Web.WebView2.WinForms;

namespace OwnswitchDesktop;

public sealed class MainForm : Form
{
    private readonly Panel _nav;
    private readonly Panel _content;
    private readonly WebView2 _web;
    private readonly Label _status;
    private readonly Dictionary<string, Button> _navButtons = new(StringComparer.OrdinalIgnoreCase);
    private AppSettings _settings;
    private string _activeNav = "dialer";
    private bool _ready;

    private static readonly (string Id, string Label, string Path)[] NavItems =
    [
        ("dialer", "Dialer", "/web-dialer"),
        ("cdr", "CDR", "/cdrs"),
        ("reports", "Reports", "/reports/latest-cdr"),
        ("billing", "Billing", "/billing/redeem-voucher"),
        ("home", "Home", "/"),
    ];

    public MainForm()
    {
        _settings = SettingsStore.Load();

        Text = "Ownswitch Dialer";
        Name = "MainForm";
        MinimumSize = new Size(1100, 700);
        Size = new Size(1280, 840);
        StartPosition = FormStartPosition.CenterScreen;
        BackColor = Color.FromArgb(16, 24, 32);
        Font = new Font("Segoe UI", 10f, FontStyle.Regular, GraphicsUnit.Point);

        _nav = new Panel
        {
            Dock = DockStyle.Left,
            Width = 196,
            BackColor = Color.FromArgb(12, 18, 26),
            Padding = new Padding(12, 16, 12, 16),
        };

        var brand = new Label
        {
            Text = "OWNSWITCH",
            AutoSize = false,
            Dock = DockStyle.Top,
            Height = 40,
            ForeColor = Color.FromArgb(120, 200, 255),
            Font = new Font("Segoe UI Semibold", 12f, FontStyle.Bold),
            TextAlign = ContentAlignment.MiddleLeft,
            Padding = new Padding(4, 0, 0, 0),
        };
        _nav.Controls.Add(brand);

        var navStack = new FlowLayoutPanel
        {
            Dock = DockStyle.Fill,
            FlowDirection = FlowDirection.TopDown,
            WrapContents = false,
            AutoScroll = true,
            Padding = new Padding(0, 12, 0, 0),
        };
        _nav.Controls.Add(navStack);
        navStack.BringToFront();

        foreach (var item in NavItems)
        {
            var btn = MakeNavButton(item.Id, item.Label);
            btn.Click += (_, _) => NavigateNav(item.Id);
            navStack.Controls.Add(btn);
            _navButtons[item.Id] = btn;
        }

        var settingsBtn = MakeNavButton("settings", "Settings");
        settingsBtn.Click += (_, _) => ShowSettings();
        navStack.Controls.Add(settingsBtn);

        _content = new Panel
        {
            Dock = DockStyle.Fill,
            BackColor = Color.FromArgb(22, 30, 40),
            Padding = new Padding(0),
        };

        _web = new WebView2
        {
            Dock = DockStyle.Fill,
            DefaultBackgroundColor = Color.FromArgb(22, 30, 40),
        };
        _content.Controls.Add(_web);

        _status = new Label
        {
            Dock = DockStyle.Bottom,
            Height = 28,
            BackColor = Color.FromArgb(10, 14, 20),
            ForeColor = Color.FromArgb(160, 176, 192),
            TextAlign = ContentAlignment.MiddleLeft,
            Padding = new Padding(10, 0, 10, 0),
            Text = "Starting…",
        };

        Controls.Add(_content);
        Controls.Add(_status);
        Controls.Add(_nav);

        HighlightNav("dialer");
        Load += async (_, _) => await InitWebViewAsync();
    }

    private Button MakeNavButton(string id, string label)
    {
        return new Button
        {
            Name = "nav_" + id,
            Text = label,
            Width = 168,
            Height = 40,
            Margin = new Padding(0, 0, 0, 8),
            FlatStyle = FlatStyle.Flat,
            BackColor = Color.FromArgb(24, 34, 46),
            ForeColor = Color.FromArgb(220, 230, 240),
            TextAlign = ContentAlignment.MiddleLeft,
            Padding = new Padding(12, 0, 0, 0),
            Cursor = Cursors.Hand,
            FlatAppearance =
            {
                BorderSize = 0,
                MouseOverBackColor = Color.FromArgb(36, 52, 72),
                MouseDownBackColor = Color.FromArgb(28, 44, 64),
            },
        };
    }

    private void HighlightNav(string id)
    {
        _activeNav = id;
        foreach (var (key, btn) in _navButtons)
        {
            var active = string.Equals(key, id, StringComparison.OrdinalIgnoreCase);
            btn.BackColor = active ? Color.FromArgb(32, 84, 128) : Color.FromArgb(24, 34, 46);
            btn.ForeColor = active ? Color.White : Color.FromArgb(220, 230, 240);
        }
    }

    private async Task InitWebViewAsync()
    {
        try
        {
            SetStatus("Loading WebView2…");
            Directory.CreateDirectory(SettingsStore.WebViewUserDataFolder);

            var env = await CoreWebView2Environment.CreateAsync(
                browserExecutableFolder: null,
                userDataFolder: SettingsStore.WebViewUserDataFolder);

            await _web.EnsureCoreWebView2Async(env);

            var core = _web.CoreWebView2;
            core.Settings.AreDefaultContextMenusEnabled = true;
            core.Settings.AreDevToolsEnabled = false;
            core.Settings.IsStatusBarEnabled = false;
            core.Settings.IsZoomControlEnabled = true;
            core.Settings.AreBrowserAcceleratorKeysEnabled = true;

            // Persist cookies/login across restarts via user data folder above.
            core.PermissionRequested += OnPermissionRequested;
            core.NavigationStarting += (_, e) => SetStatus("Loading " + ShortUrl(e.Uri));
            core.NavigationCompleted += (_, e) =>
            {
                SetStatus(e.IsSuccess
                    ? "Connected · " + ShortUrl(core.Source)
                    : "Navigation failed");
            };
            core.NewWindowRequested += (_, e) =>
            {
                // Keep links inside this shell.
                e.Handled = true;
                if (!string.IsNullOrWhiteSpace(e.Uri))
                {
                    core.Navigate(e.Uri);
                }
            };

            _ready = true;
            SetStatus("Ready · " + _settings.PortalUrl);
            NavigateNav("dialer");
        }
        catch (Exception ex)
        {
            SetStatus("WebView2 failed to start");
            MessageBox.Show(
                this,
                "Could not start the embedded browser (WebView2).\n\n"
                + "Install the Microsoft Edge WebView2 Runtime, then reopen Ownswitch Dialer.\n\n"
                + ex.Message,
                "Ownswitch Dialer",
                MessageBoxButtons.OK,
                MessageBoxIcon.Error);
        }
    }

    private void OnPermissionRequested(object? sender, CoreWebView2PermissionRequestedEventArgs e)
    {
        // Dialer needs mic (and sometimes camera) for WebRTC.
        if (e.PermissionKind is CoreWebView2PermissionKind.Microphone
            or CoreWebView2PermissionKind.Camera)
        {
            e.State = CoreWebView2PermissionState.Allow;
            e.Handled = true;
            return;
        }

        // Notifications / geo not required.
        if (e.PermissionKind is CoreWebView2PermissionKind.Geolocation
            or CoreWebView2PermissionKind.Notifications)
        {
            e.State = CoreWebView2PermissionState.Deny;
            e.Handled = true;
        }
    }

    private void NavigateNav(string id)
    {
        var item = NavItems.FirstOrDefault(x => x.Id == id);
        if (item.Id is null)
        {
            return;
        }

        HighlightNav(id);
        NavigatePath(item.Path);
    }

    private void NavigatePath(string path)
    {
        if (!_ready || _web.CoreWebView2 is null)
        {
            return;
        }

        var uri = SettingsStore.Combine(_settings.PortalUrl, path);
        SetStatus("Opening " + uri);
        _web.CoreWebView2.Navigate(uri.ToString());
    }

    private void ShowSettings()
    {
        using var dlg = new Form
        {
            Text = "Settings",
            FormBorderStyle = FormBorderStyle.FixedDialog,
            StartPosition = FormStartPosition.CenterParent,
            MinimizeBox = false,
            MaximizeBox = false,
            ShowInTaskbar = false,
            ClientSize = new Size(480, 160),
            BackColor = Color.FromArgb(22, 30, 40),
            ForeColor = Color.White,
            Font = Font,
        };

        var lbl = new Label
        {
            Text = "Portal URL",
            Left = 16,
            Top = 20,
            AutoSize = true,
        };
        var box = new TextBox
        {
            Left = 16,
            Top = 48,
            Width = 448,
            Text = _settings.PortalUrl,
        };
        var ok = new Button
        {
            Text = "Save",
            DialogResult = DialogResult.OK,
            Left = 280,
            Top = 100,
            Width = 88,
        };
        var cancel = new Button
        {
            Text = "Cancel",
            DialogResult = DialogResult.Cancel,
            Left = 376,
            Top = 100,
            Width = 88,
        };
        dlg.Controls.AddRange([lbl, box, ok, cancel]);
        dlg.AcceptButton = ok;
        dlg.CancelButton = cancel;

        if (dlg.ShowDialog(this) != DialogResult.OK)
        {
            return;
        }

        var next = SettingsStore.NormalizePortalUrl(box.Text);
        if (string.Equals(next, _settings.PortalUrl, StringComparison.OrdinalIgnoreCase))
        {
            return;
        }

        _settings.PortalUrl = next;
        SettingsStore.Save(_settings);
        SetStatus("Portal URL saved · " + next);
        NavigateNav(_activeNav);
    }

    private void SetStatus(string text)
    {
        if (InvokeRequired)
        {
            BeginInvoke(() => _status.Text = text);
            return;
        }

        _status.Text = text;
    }

    private static string ShortUrl(string? uri)
    {
        if (string.IsNullOrWhiteSpace(uri))
        {
            return "";
        }

        try
        {
            var u = new Uri(uri);
            return u.Host + u.AbsolutePath;
        }
        catch
        {
            return uri;
        }
    }
}
