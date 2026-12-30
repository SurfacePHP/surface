use nsh_core::desktop::{TitleBarControls, TitleBarStyle};
use surface_nsh_backend::window_attributes;

#[test]
fn reads_the_main_window_options() {
    let options = window_attributes(
        r#"{"title":"Notes","smoothWheel":true,"titleBar":{"style":"hidden","controls":"app"},"minSize":{"width":400,"height":560}}"#,
    )
    .unwrap();
    assert_eq!(options.title.as_deref(), Some("Notes"));
    assert_eq!(options.smooth_wheel, Some(true));
    let bar = options.title_bar.unwrap();
    assert_eq!(bar.style, TitleBarStyle::Hidden);
    assert_eq!(bar.controls, TitleBarControls::App);
    assert_eq!(options.min_size.unwrap().unwrap().width.0, 400.0);
    assert_eq!(options.resizable, None);
}

#[test]
fn refuses_options_it_cannot_use() {
    assert!(window_attributes("{").is_err());
    assert!(window_attributes("[]").is_err());
    assert!(window_attributes(r#"{"titleBar":{"style":"sideways"}}"#).is_err());
    for (json, field) in [
        (r#"{"minSzie":{}}"#, "minSzie"),
        (r#"{"title":" "}"#, "title"),
        (r#"{"title":"x\u0000y"}"#, "title"),
        (r#"{"aspectRatio":-2}"#, "aspectRatio"),
        (r#"{"minSize":{"width":0,"height":560}}"#, "minSize"),
        (
            r#"{"minSize":{"width":400,"height":560},"maxSize":{"width":600,"height":400}}"#,
            "maxSize",
        ),
    ] {
        let error = window_attributes(json).unwrap_err();
        assert!(error.contains(field), "{json}: {error}");
    }
}

#[test]
fn supports_unset_size_limits() {
    let options = window_attributes(r#"{"minSize":null,"maxSize":null}"#).unwrap();
    assert_eq!(options.min_size, Some(None));
    assert_eq!(options.max_size, Some(None));
}
