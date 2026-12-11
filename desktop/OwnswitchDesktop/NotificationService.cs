using System.Windows;
using System.Windows.Forms;
using Application = System.Windows.Application;

namespace OwnswitchDesktop;

/// <summary>System tray + balloon / toast-style notifications.</summary>
public sealed class NotificationService : IDisposable
{
    private readonly NotifyIcon _tray;
    private readonly Window _owner;
    private bool _exitRequested;

    public NotificationService(Window owner)
    {
        _owner = owner;
        _tray = new NotifyIcon
        {
            Visible = true,
            Text = "ON Switch Softphone",
            Icon = System.Drawing.SystemIcons.Application,
        };
        _tray.DoubleClick += (_, _) => ShowMain();
        var menu = new ContextMenuStrip();
        menu.Items.Add("Open Softphone", null, (_, _) => ShowMain());
        menu.Items.Add("Dialer", null, (_, _) =>
        {
            ShowMain();
            if (_owner is MainWindow mw) mw.NavigateTo("dialer");
        });
        menu.Items.Add(new ToolStripSeparator());
        menu.Items.Add("Exit", null, (_, _) => ExitApp());
        _tray.ContextMenuStrip = menu;

        _owner.Closing += OwnerOnClosing;
        _owner.StateChanged += (_, _) =>
        {
            if (_owner.WindowState == WindowState.Minimized)
            {
                _owner.Hide();
                Notify("ON Switch Softphone", "Still running in the system tray.", ToolTipIcon.Info);
            }
        };
    }

    public bool ExitRequested => _exitRequested;

    public void Notify(string title, string message, ToolTipIcon icon = ToolTipIcon.Info)
    {
        if (!App.Settings.NotificationsEnabled) return;
        try
        {
            _tray.BalloonTipTitle = title;
            _tray.BalloonTipText = message;
            _tray.BalloonTipIcon = icon;
            _tray.ShowBalloonTip(4000);
        }
        catch
        {
            // ignore
        }
    }

    public void ShowMain()
    {
        _owner.Show();
        _owner.WindowState = WindowState.Normal;
        _owner.Activate();
    }

    private void OwnerOnClosing(object? sender, System.ComponentModel.CancelEventArgs e)
    {
        if (_exitRequested) return;
        e.Cancel = true;
        _owner.Hide();
        Notify("ON Switch Softphone", "Minimized to tray. Right-click the tray icon to Exit.", ToolTipIcon.Info);
    }

    public void ExitApp()
    {
        _exitRequested = true;
        _tray.Visible = false;
        Application.Current.Shutdown();
    }

    public void Dispose()
    {
        _tray.Visible = false;
        _tray.Dispose();
    }
}
