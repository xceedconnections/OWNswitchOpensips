using System.Net.Http;
using System.Windows;
using Application = System.Windows.Application;

namespace OwnswitchDesktop;

public partial class LoginWindow : Window
{
    public LoginWindow()
    {
        InitializeComponent();
        DomainBox.Text = App.Settings.Domain;
        LoginBox.Text = App.Settings.Login;
        RememberBox.IsChecked = App.Settings.RememberMe;
        Loaded += async (_, _) => await TryAutoLoginAsync();
    }

    private async Task TryAutoLoginAsync()
    {
        if (string.IsNullOrWhiteSpace(App.Settings.Token) || !App.Settings.RememberMe)
        {
            return;
        }
        ErrorText.Text = "Restoring session…";
        try
        {
            App.Api.Configure(App.Settings.Domain, App.Settings.Token);
            var me = await App.Api.MeAsync();
            if (me.Ok && me.User != null)
            {
                OpenMain(me.Menus, me.SipAccounts, me.User);
                return;
            }
        }
        catch
        {
            // fall through to manual login
        }
        App.Settings.Token = "";
        App.SaveSettings();
        ErrorText.Text = "";
    }

    private async void SignIn_Click(object sender, RoutedEventArgs e)
    {
        ErrorText.Text = "";
        var domain = DomainBox.Text.Trim();
        var login = LoginBox.Text.Trim();
        var pass = PasswordBox.Password;
        if (domain == "" || login == "" || pass == "")
        {
            ErrorText.Text = "Domain, username, and password are required.";
            return;
        }

        LoginButton.IsEnabled = false;
        ErrorText.Text = "Signing in…";
        try
        {
            var res = await App.Api.LoginAsync(domain, login, pass);
            if (!res.Ok || string.IsNullOrWhiteSpace(res.Token) || res.User is null)
            {
                ErrorText.Text = res.Error ?? "Login failed.";
                return;
            }

            App.Settings.Domain = SettingsStore.NormalizeDomain(domain);
            App.Settings.Login = login;
            App.Settings.RememberMe = RememberBox.IsChecked == true;
            App.Settings.Token = App.Settings.RememberMe ? res.Token : "";
            App.SaveSettings();
            App.Api.Configure(App.Settings.Domain, res.Token);

            OpenMain(res.Menus, res.SipAccounts, res.User);
        }
        catch (HttpRequestException ex)
        {
            ErrorText.Text = "Could not reach " + domain + " — check internet / domain. " + ex.Message;
        }
        catch (Exception ex)
        {
            ErrorText.Text = "Login error: " + ex.Message;
        }
        finally
        {
            LoginButton.IsEnabled = true;
        }
    }

    private void OpenMain(List<MenuDto>? menus, List<SipAccountDto>? accounts, UserDto user)
    {
        var main = new MainWindow(menus ?? [], accounts ?? [], user);
        Application.Current.MainWindow = main;
        main.Show();
        Close();
    }
}
