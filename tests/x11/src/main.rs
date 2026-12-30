//! Short-lived XTest client for the private Xwayland display created by tests.
use std::{env, io::Write, thread::sleep, time::Duration};
use x11rb::{
    connection::Connection,
    protocol::{xproto::*, xtest::ConnectionExt as _},
    CURRENT_TIME,
};

fn main() -> Result<(), Box<dyn std::error::Error>> {
    let args: Vec<_> = env::args().collect();
    let (conn, screen) = x11rb::connect(Some(&env::var("SURFACE_TEST_DISPLAY")?))?;
    let setup = conn.setup();
    let root = setup.roots[screen].root;
    let atom = |name: &[u8]| conn.intern_atom(false, name).unwrap().reply().unwrap().atom;
    if args[1] == "find" || args[1] == "dialog" {
        for id in conn.query_tree(root)?.reply()?.children {
            let Ok(attrs) = conn.get_window_attributes(id)?.reply() else {
                continue;
            };
            if attrs.map_state != MapState::VIEWABLE {
                continue;
            }
            if args[1] == "dialog" {
                // System chooser titles vary with GTK and the current locale.
                let parent: Window = args[2].parse()?;
                if let Ok(prop) = conn
                    .get_property(
                        false,
                        id,
                        AtomEnum::WM_TRANSIENT_FOR,
                        AtomEnum::WINDOW,
                        0,
                        1,
                    )?
                    .reply()
                {
                    if prop.value32().and_then(|mut ids| ids.next()) == Some(parent) {
                        println!("{id}");
                        return Ok(());
                    }
                }
                continue;
            }
            for prop in [atom(b"_NET_WM_NAME"), AtomEnum::WM_NAME.into()] {
                if let Ok(title) = conn
                    .get_property(false, id, prop, AtomEnum::ANY, 0, 1024)?
                    .reply()
                {
                    if title.value == args[2].as_bytes() {
                        println!("{id}");
                        return Ok(());
                    }
                }
            }
        }
        return Ok(());
    }
    let id: Window = args[2].parse()?;
    let origin = conn.translate_coordinates(id, root, 0, 0)?.reply()?;
    let input = |kind, detail, x, y| {
        conn.xtest_fake_input(kind, detail, CURRENT_TIME, root, x, y, 0)?
            .check()?;
        Ok::<_, Box<dyn std::error::Error>>(())
    };
    match args[1].as_str() {
        "focus" => {
            let mut config = ConfigureWindowAux::new().x(0).y(0);
            if args.len() == 5 {
                config = config
                    .width(args[3].parse::<u32>()?)
                    .height(args[4].parse::<u32>()?);
            }
            conn.configure_window(id, &config)?.check()?;
            conn.set_input_focus(InputFocus::PARENT, id, CURRENT_TIME)?
                .check()?;
        }
        "close" => {
            let msg = ClientMessageEvent::new(
                32,
                id,
                atom(b"WM_PROTOCOLS"),
                [atom(b"WM_DELETE_WINDOW"), CURRENT_TIME, 0, 0, 0],
            );
            conn.send_event(false, id, EventMask::NO_EVENT, msg)?
                .check()?;
        }
        "shot" => {
            let geom = conn.get_geometry(id)?.reply()?;
            let screen = conn.get_geometry(root)?.reply()?;
            let (x, y) = (origin.dst_x, origin.dst_y);
            let w = geom.width.min(screen.width.saturating_sub(x.try_into()?));
            let h = geom.height.min(screen.height.saturating_sub(y.try_into()?));
            let image = conn
                .get_image(ImageFormat::Z_PIXMAP, root, x, y, w, h, u32::MAX)?
                .reply()?;
            let mut out = std::io::stdout().lock();
            writeln!(out, "P6\n{w} {h}\n255")?;
            assert_eq!(image.data.len(), w as usize * h as usize * 4);
            for pixel in image.data.chunks_exact(4) {
                out.write_all(&[pixel[2], pixel[1], pixel[0]])?;
            }
        }
        "move" | "click" | "drag" => {
            let x = origin.dst_x + args[3].parse::<i16>()?;
            let y = origin.dst_y + args[4].parse::<i16>()?;
            input(MOTION_NOTIFY_EVENT, 0, x, y)?;
            if args[1] == "move" {
                let pointer = conn.query_pointer(id)?.reply()?;
                if !pointer.same_screen || (pointer.root_x, pointer.root_y) != (x, y) {
                    return Err("Pointer did not reach the requested position".into());
                }
                return Ok(());
            }
            input(BUTTON_PRESS_EVENT, 1, 0, 0)?;
            if args[1] == "drag" {
                let end = origin.dst_x + args[5].parse::<i16>()?;
                for step in 1..=10 {
                    input(MOTION_NOTIFY_EVENT, 0, x + (end - x) * step / 10, y)?;
                    sleep(Duration::from_millis(30));
                }
            }
            input(BUTTON_RELEASE_EVENT, 1, 0, 0)?;
        }
        "type" | "key" => {
            let first = setup.min_keycode;
            let map = conn
                .get_keyboard_mapping(first, setup.max_keycode - first + 1)?
                .reply()?;
            let code = |sym| {
                map.keysyms
                    .chunks(map.keysyms_per_keycode.into())
                    .position(|row| row.contains(&sym))
                    .map(|i| i as u8 + first)
                    .ok_or("Unknown key")
            };
            if args[1] == "key" {
                let keys = args[3..]
                    .iter()
                    .map(|name| {
                        code(match name.as_str() {
                            "ctrl" => 0xffe3,
                            "alt" => 0xffe9,
                            "shift" => 0xffe1,
                            "enter" => 0xff0d,
                            "escape" => 0xff1b,
                            "tab" => 0xff09,
                            "space" => 0x20,
                            "down" => 0xff54,
                            "up" => 0xff52,
                            "left" => 0xff51,
                            "right" => 0xff53,
                            "backspace" => 0xff08,
                            other if other.len() == 1 => other.as_bytes()[0] as u32,
                            _ => return Err("Unknown key"),
                        })
                    })
                    .collect::<Result<Vec<_>, _>>()?;
                for &key in &keys {
                    input(KEY_PRESS_EVENT, key, 0, 0)?;
                }
                for &key in keys.iter().rev() {
                    input(KEY_RELEASE_EVENT, key, 0, 0)?;
                }
                return Ok(());
            }
            for ch in args[3].chars() {
                // Choose the level from the active ASCII keymap. In particular
                // a generated path can contain '_' (Shift + '-').
                let (key, shift) = map
                    .keysyms
                    .chunks(map.keysyms_per_keycode.into())
                    .enumerate()
                    .find_map(|(i, row)| {
                        row.iter()
                            .take(2)
                            .position(|&sym| sym == ch as u32)
                            .map(|level| (first + i as u8, level == 1))
                    })
                    .ok_or("Unsupported character in X11 keyboard group")?;
                if shift {
                    input(KEY_PRESS_EVENT, code(0xffe1)?, 0, 0)?;
                }
                input(KEY_PRESS_EVENT, key, 0, 0)?;
                input(KEY_RELEASE_EVENT, key, 0, 0)?;
                if shift {
                    input(KEY_RELEASE_EVENT, code(0xffe1)?, 0, 0)?;
                }
            }
        }
        _ => return Err("Unknown X11 probe operation".into()),
    }
    Ok(())
}
