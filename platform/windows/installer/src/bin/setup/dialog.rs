//! Native Windows task dialogs, which bring their own keyboard, screen reader and scaling support.

use anyhow::Result;
use std::{
    sync::{
        Mutex,
        atomic::{AtomicBool, AtomicU32, Ordering},
    },
    thread,
};
use windows::{
    Win32::{
        Foundation::{HWND, LPARAM, S_FALSE, S_OK, WPARAM},
        UI::{
            Controls::{
                TASKDIALOG_BUTTON, TASKDIALOG_COMMON_BUTTON_FLAGS, TASKDIALOG_NOTIFICATIONS,
                TASKDIALOGCONFIG, TASKDIALOGCONFIG_0, TD_ERROR_ICON, TDCBF_CANCEL_BUTTON,
                TDCBF_CLOSE_BUTTON, TDF_ALLOW_DIALOG_CANCELLATION, TDF_CALLBACK_TIMER,
                TDF_SHOW_PROGRESS_BAR, TDM_CLICK_BUTTON, TDM_ENABLE_BUTTON,
                TDM_SET_PROGRESS_BAR_POS, TDN_BUTTON_CLICKED, TDN_CREATED, TDN_TIMER,
                TaskDialogIndirect,
            },
            Shell::ShellExecuteW,
            WindowsAndMessaging::{IDCANCEL, SW_SHOWNORMAL, SendMessageW},
        },
    },
    core::{BOOL, HRESULT, HSTRING, PCWSTR, w},
};

const ACCEPT: i32 = 100;

pub struct Question<'a> {
    pub title: &'a str,
    pub heading: &'a str,
    pub text: &'a str,
    pub button: &'a str,
    pub checkbox: Option<&'a str>,
    /// The work is done, so the other button closes the dialog instead of cancelling.
    pub finished: bool,
}

/// Returns whether the checkbox was ticked, or `None` when the user cancelled.
pub fn ask(question: &Question) -> Result<Option<bool>> {
    let (title, heading) = (
        HSTRING::from(question.title),
        HSTRING::from(question.heading),
    );
    let (text, button) = (HSTRING::from(question.text), HSTRING::from(question.button));
    let checkbox = question.checkbox.map(HSTRING::from);
    let buttons = [TASKDIALOG_BUTTON {
        nButtonID: ACCEPT,
        pszButtonText: PCWSTR(button.as_ptr()),
    }];
    let config = TASKDIALOGCONFIG {
        dwFlags: TDF_ALLOW_DIALOG_CANCELLATION,
        dwCommonButtons: if question.finished {
            TDCBF_CLOSE_BUTTON
        } else {
            TDCBF_CANCEL_BUTTON
        },
        cButtons: 1,
        pButtons: buttons.as_ptr(),
        nDefaultButton: ACCEPT,
        pszVerificationText: checkbox
            .as_ref()
            .map_or(PCWSTR::null(), |text| PCWSTR(text.as_ptr())),
        ..config(&title, &heading, &text)
    };
    let (mut pressed, mut checked) = (0, BOOL(0));
    unsafe { TaskDialogIndirect(&config, Some(&mut pressed), None, Some(&mut checked))? };
    Ok((pressed == ACCEPT).then_some(checked.as_bool()))
}

pub fn information(title: &str, heading: &str) {
    message(title, heading, "", false);
}

pub fn error(text: &str) {
    message("Setup", "Setup could not finish", text, true);
}

/// Opens a web page in the user's browser.
pub fn open(url: &str) {
    unsafe {
        ShellExecuteW(
            None,
            w!("open"),
            &HSTRING::from(url),
            None,
            None,
            SW_SHOWNORMAL,
        );
    }
}

fn message(title: &str, heading: &str, text: &str, error: bool) {
    let (title, heading, text) = (
        HSTRING::from(title),
        HSTRING::from(heading),
        HSTRING::from(text),
    );
    let mut config = TASKDIALOGCONFIG {
        dwFlags: TDF_ALLOW_DIALOG_CANCELLATION,
        dwCommonButtons: TDCBF_CLOSE_BUTTON,
        ..config(&title, &heading, &text)
    };
    if error {
        config.Anonymous1 = TASKDIALOGCONFIG_0 {
            pszMainIcon: TD_ERROR_ICON,
        };
    }
    // Nothing is left to try when even this fails.
    let _ = unsafe { TaskDialogIndirect(&config, None, None, None) };
}

struct Progress<'a> {
    percent: &'a AtomicU32,
    finished: AtomicBool,
}

/// Shows a progress bar while `work` runs on another thread.
pub fn progress(
    title: &str,
    heading: &str,
    percent: &AtomicU32,
    work: impl FnOnce() -> Result<()> + Send,
) -> Result<()> {
    let (title, heading, text) = (HSTRING::from(title), HSTRING::from(heading), HSTRING::new());
    let state = Progress {
        percent,
        finished: AtomicBool::new(false),
    };
    let result = Mutex::new(Ok(()));
    let config = TASKDIALOGCONFIG {
        dwFlags: TDF_SHOW_PROGRESS_BAR | TDF_CALLBACK_TIMER,
        dwCommonButtons: TDCBF_CANCEL_BUTTON,
        pfCallback: Some(update),
        lpCallbackData: &raw const state as isize,
        ..config(&title, &heading, &text)
    };
    thread::scope(|scope| {
        scope.spawn(|| {
            // Set even when the work panics, or the dialog would stay open forever.
            struct Finish<'a>(&'a AtomicBool);
            impl Drop for Finish<'_> {
                fn drop(&mut self) {
                    self.0.store(true, Ordering::Release);
                }
            }
            let _finish = Finish(&state.finished);
            *result.lock().unwrap() = work();
        });
        unsafe { TaskDialogIndirect(&config, None, None, None) }
    })?;
    result.into_inner().unwrap()
}

/// Called by Windows about five times a second while the progress dialog is open.
unsafe extern "system" fn update(
    window: HWND,
    notification: u32,
    _: WPARAM,
    _: LPARAM,
    data: isize,
) -> HRESULT {
    let state = unsafe { &*(data as *const Progress) };
    let finished = state.finished.load(Ordering::Acquire);
    let send = |message: i32, first: usize, second: isize| unsafe {
        SendMessageW(
            window,
            message as u32,
            Some(WPARAM(first)),
            Some(LPARAM(second)),
        );
    };
    match TASKDIALOG_NOTIFICATIONS(notification as i32) {
        TDN_CREATED => send(TDM_ENABLE_BUTTON.0, IDCANCEL.0 as usize, 0),
        TDN_TIMER => {
            send(
                TDM_SET_PROGRESS_BAR_POS.0,
                state.percent.load(Ordering::Relaxed) as usize,
                0,
            );
            if finished {
                send(TDM_ENABLE_BUTTON.0, IDCANCEL.0 as usize, 1);
                send(TDM_CLICK_BUTTON.0, IDCANCEL.0 as usize, 0);
            }
        }
        // Closing the dialog early would hide work that still runs.
        TDN_BUTTON_CLICKED if !finished => return S_FALSE,
        _ => {}
    }
    S_OK
}

fn config(title: &HSTRING, heading: &HSTRING, text: &HSTRING) -> TASKDIALOGCONFIG {
    TASKDIALOGCONFIG {
        cbSize: size_of::<TASKDIALOGCONFIG>() as u32,
        dwCommonButtons: TASKDIALOG_COMMON_BUTTON_FLAGS(0),
        pszWindowTitle: PCWSTR(title.as_ptr()),
        pszMainInstruction: PCWSTR(heading.as_ptr()),
        pszContent: PCWSTR(text.as_ptr()),
        ..Default::default()
    }
}
