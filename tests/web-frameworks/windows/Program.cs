using System;
using System.Diagnostics;
using System.Windows.Forms;
using Microsoft.Web.WebView2.WinForms;

static class Program
{
    [STAThread]
    static int Main()
    {
        var launch = new Uri(Environment.GetEnvironmentVariable("SURFACE_TEST_URL"));
        var script = Environment.GetEnvironmentVariable("SURFACE_TEST_SCRIPT");
        var code = 1;
        Process browser = null;
        using var form = new Form { Width = 640, Height = 480 };
        using var web = new WebView2 {
            Dock = DockStyle.Fill,
            CreationProperties = new CoreWebView2CreationProperties {
                UserDataFolder = Environment.GetEnvironmentVariable("SURFACE_TEST_PROFILE")
            }
        };
        form.Controls.Add(web);
        web.CoreWebView2InitializationCompleted += (sender, e) => {
            if (e.IsSuccess) {
                browser = Process.GetProcessById(checked((int)web.CoreWebView2.BrowserProcessId));
                // Hold the process handle before disposing the last WebView2 controller.
                _ = browser.Handle;
            }
        };
        web.NavigationStarting += (_, e) => {
            var next = new Uri(e.Uri);
            e.Cancel = next.Scheme != launch.Scheme || next.Authority != launch.Authority;
        };
        web.NavigationCompleted += async (_, e) => {
            try {
                var result = e.IsSuccess ? await web.ExecuteScriptAsync(script) : "failed";
                Console.WriteLine("WebView2: " + result);
                if (result == "\"submitted\"") return;
                if (result == "\"passed\"") code = 0;
            } catch (Exception error) {
                Console.Error.WriteLine(error.Message);
            }
            form.Close();
        };
        form.Shown += (_, _) => web.Source = launch;
        Application.Run(form);
        web.Dispose();
        using (browser) {
            if (browser == null || !browser.WaitForExit(15000)) {
                Console.Error.WriteLine("WebView2 browser did not shut down");
                return 1;
            }
        }
        return code;
    }
}
