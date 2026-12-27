//! Virtualized lists of PHP snapshot nodes using NSH's recycled Rust cells.
use crate::{EventSink, Node, SurfaceEvent, refs::SurfaceRef};
use nsh_core::prelude::*;
use nsh_core::element::{self as e, ListLayout, ReadSignal, Scrollable};

fn slot(node: &Node) -> Option<&str> {
    node.props.get("slot").or_else(|| node.props.get("componentSlot"))
        .and_then(|value| value.as_str())
}

pub(crate) fn render(sig: ReadSignal<Node>, sink: &EventSink) -> AnyElement {
    let initial = sig.get_untracked();
    let id = initial.id.clone();
    let attrs = initial.props.get("attributes").and_then(|value| value.as_object())
        .cloned().unwrap_or_default();
    let mut has_slots = false;
    for child in initial.children.iter() {
        if let Some(name) = slot(child) {
            has_slots = true;
            if !["header", "footer", "empty"].contains(&name) {
                return crate::error_element(format!("nsh: List has no slot '{name}'"));
            }
        }
    }
    let known = ["estimatedItemSize", "columns", "horizontal", "inverted", "rowGap",
             "columnGap", "contentPadding", "scrollbar", "followEnd", "followEndAnimated", "testID", "fadingEdgeLength"];
    for name in attrs.keys() {
        if !name.starts_with("data-") && !known.contains(&name.as_str()) && !crate::host::props("List").any(|p| p == name) {
            return crate::error_element(format!("nsh: List has no prop '{name}'"));
        }
    }
    let number = |name: &str, default| attrs.get(name).and_then(|v| v.as_f64())
        .map(|value| value as f32).unwrap_or(default);
    let flag = |name: &str, default| attrs.get(name).and_then(|v| v.as_bool()).unwrap_or(default);
    let rows = sig;
    let row_sink = sink.clone();
    let mut list = e::list(
        move || rows.with(|node| if has_slots {
            node.children.iter().filter(|row| slot(row).is_none()).count()
        } else {
            node.children.len()
        }),
        move |position| {
            let row_sink = row_sink.clone();
            e::each(
                move || rows.with(|node| {
                    // stable_key remounts the list when its slot names change.
                    let index = position.index();
                    let row = if has_slots {
                        node.children.iter().filter(|row| slot(row).is_none()).nth(index)
                    } else {
                        node.children.get(index)
                    };
                    row.cloned().into_iter().collect::<Vec<_>>()
                }),
                crate::stable_key,
                move |row, _| crate::render_stable_node(row, &row_sink),
            )
        },
    ).keys(move || rows.with(|node| node.children.iter().filter(|row| slot(row).is_none())
        .map(|row| row.id.clone()).collect::<Vec<_>>()))
        .estimated_item_size(px(number("estimatedItemSize", 50.0).max(1.0)))
        .columns(number("columns", 1.0).max(1.0) as u32)
        .row_gap(px(number("rowGap", 0.0)))
        .column_gap(px(number("columnGap", 0.0)))
        .content_padding(px(number("contentPadding", 0.0)))
        .scrollbar(flag("scrollbar", true))
        .app_class(move || sig.with(|node| crate::classes(node)))
        .test_id(attrs.get("testID").and_then(|v| v.as_str()).unwrap_or(&id))
        .surface_ref(&id);
    if flag("horizontal", false) { list = list.horizontal(); }
    if let Some(value) = attrs.get("fadingEdgeLength") {
        match crate::nsh_bridge::fading_edge(value) {
            Ok(edge) => list = list.fading_edge_length(move || edge),
            Err(error) => return crate::error_element(error),
        }
    }
    if flag("inverted", false) { list = list.inverted(); }
    if let Some(value) = attrs.get("followEnd") {
        let threshold = match value {
            serde_json::Value::Null => None,
            serde_json::Value::Number(_) => Some(px(number("followEnd", 0.0))),
            _ => return crate::error_element("nsh: List followEnd expects a number or null"),
        };
        list = list.follow_end(move || threshold);
    }
    if let Some(value) = attrs.get("followEndAnimated") {
        let Some(animated) = value.as_bool() else {
            return crate::error_element("nsh: List followEndAnimated expects a boolean");
        };
        list = list.follow_end_animated(animated);
    }
    let subscribed = initial.props.get("events").and_then(|v| v.as_array()).into_iter().flatten()
        .filter_map(|v| v.as_str().map(str::to_owned)).collect::<Vec<_>>();
    list = match crate::host::extend(list, "List", &attrs, &known, &subscribed,
        &["scroll","loadMore","loadMoreAtStart","viewableItemsChange"], &id, sink) {
        Ok(list) => list,
        Err(message) => return crate::error_element(message),
    };
    for name in ["header", "footer", "empty"] {
        if initial.children.iter().any(|child| slot(child) == Some(name)) {
            let sink = sink.clone();
            let content = e::each(
                move || sig.with(|node| node.children.iter().filter(|child| slot(child) == Some(name))
                    .cloned().collect::<Vec<_>>()),
                crate::stable_key,
                move |node, _| crate::render_stable_node(node, &sink),
            );
            list = match name {
                "header" => list.header(content),
                "footer" => list.footer(content),
                _ => list.empty(content),
            };
        }
    }
    let event = |name| {
        let sink = sink.clone();
        let id = id.clone();
        move |value: serde_json::Value| {
            if sig.with_untracked(|node| node.props.get("events").and_then(|v| v.as_array())
                .is_none_or(|events| events.iter().any(|event| event.as_str() == Some(name)))) {
                sink(SurfaceEvent { id: id.clone(), name, value: Some(value) });
            }
        }
    };
    let load = event("loadMore");
    let start = event("loadMoreAtStart");
    let visible = event("viewableItemsChange");
    let scroll = event("scroll");
    list.on_load_more(move |_: &()| load(serde_json::Value::Null))
        .on_load_more_at_start(move |_: &()| start(serde_json::Value::Null))
        .on_viewable_items_change(move |items: &e::ViewableItems| visible(serde_json::json!({
            "viewable": items.viewable, "previous": items.previous,
            "changed": items.changed().collect::<Vec<_>>(),
        })))
        .on_scroll(move |event: &e::ScrollEvent| scroll(crate::nsh_bridge::scroll_json(event)))
        .into_element()
}
