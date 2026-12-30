//! Native element handles, scoped to the NSH engine and their mounted owners.
use nsh_core::element::{self as e, Api, Component, ComponentElement, Element, ElementRef};
use nsh_core::{EventKind, EventPayload};
use serde_json::Value;
use std::{cell::RefCell, collections::HashMap, rc::Rc};

type Listeners = Rc<RefCell<Vec<(EventKind, e::Owner)>>>;

#[derive(Default)]
struct Refs(Rc<RefCell<HashMap<String, (Listeners, MountedRef)>>>);

type ComponentCall = Rc<dyn Fn(&str, &[Value]) -> Result<Value, String>>;

#[derive(Clone)]
enum MountedRef {
    Element(ElementRef),
    Component(ComponentCall),
}

fn register(id: &str, handle: MountedRef) {
    let entries = e::global::<Refs>().with_untracked(|refs| refs.0.clone());
    let owner = Listeners::default();
    let id = id.to_owned();
    entries
        .borrow_mut()
        .insert(id.clone(), (owner.clone(), handle));
    e::cleanup(move || {
        for (_, listener) in owner.take() {
            listener.dispose();
        }
        let mut entries = entries.borrow_mut();
        if entries
            .get(&id)
            .is_some_and(|(current, _)| Rc::ptr_eq(current, &owner))
        {
            entries.remove(&id);
        }
    });
}

// A ref observer lives beyond the request that installs it. Dispose its
// NSH owner on replacement, explicit removal (null), or element cleanup.
pub(crate) fn listen(id: &str, kind: EventKind, value: &Value) -> Result<(), String> {
    use e::{Arg, Callback, JsHost, JsIn};
    let Some((listeners, MountedRef::Element(handle))) =
        e::global::<Refs>().with_untracked(|refs| refs.0.borrow().get(id).cloned())
    else {
        return Err(format!("Expected a mounted element '{id}'"));
    };
    let callback = if value.is_null() {
        None
    } else {
        let host = crate::nsh_bridge::JsonHost::with_call(std::slice::from_ref(value), None);
        Some(
            Callback::<Value>::from_js(JsIn::new(&host, host.arg(0)))
                .map_err(|error| error.to_string())?,
        )
    };
    let index = listeners.borrow().iter().position(|(key, _)| *key == kind);
    if let Some(index) = index {
        let (_, old) = listeners.borrow_mut().swap_remove(index);
        old.dispose();
    }
    if let Some(callback) = callback {
        let (owner, ()) = e::create_root(|| match kind {
            EventKind::MouseMove => handle.listen_mouse_move(move |event| {
                callback.post(crate::host::payload(&EventPayload::Mouse(*event)))
            }),
            EventKind::Wheel => handle.listen_wheel(move |event| {
                callback.post(crate::host::payload(&EventPayload::Wheel(*event)))
            }),
            EventKind::Scroll => handle
                .listen_scroll(move |event| callback.post(crate::nsh_bridge::scroll_json(event))),
            _ => unreachable!("unsupported element listener"),
        });
        listeners.borrow_mut().push((kind, owner));
    }
    Ok(())
}

fn mounted(id: &str) -> Option<MountedRef> {
    e::global::<Refs>()
        .with_untracked(|refs| refs.0.borrow().get(id).map(|(_, handle)| handle.clone()))
}

pub(crate) trait SurfaceRef: Element {
    fn surface_ref(self, id: &str) -> Self {
        let handle = e::element_ref();
        register(id, MountedRef::Element(handle));
        self.element_ref(&handle)
    }
}

impl<T: Element> SurfaceRef for T {}

pub(crate) fn resolve(id: &str) -> Result<ElementRef, String> {
    match mounted(id) {
        Some(MountedRef::Element(handle)) if handle.node().is_some() => Ok(handle),
        Some(MountedRef::Component(_)) => {
            Err(format!("NSH node '{id}' has a component API reference"))
        }
        _ => Err(format!("NSH element '{id}' is not mounted")),
    }
}

pub(crate) fn id_for_node(node: nsh_core::NodeId) -> Option<String> {
    e::try_global::<Refs>()?.with_untracked(|refs| {
        refs.0
            .borrow()
            .iter()
            .find_map(|(id, (_, handle))| match handle {
                MountedRef::Element(handle) if handle.node() == Some(node) => Some(id.clone()),
                _ => None,
            })
    })
}

pub(crate) fn attach_component<C: Component, A: Api>(
    element: ComponentElement<C>,
    id: &str,
    component_ref: bool,
) -> Result<ComponentElement<C>, String> {
    if !component_ref {
        return Ok(element.surface_ref(id));
    }
    let handle = e::component_ref::<C>();
    let id_for_call = id.to_owned();
    register(
        id,
        MountedRef::Component(Rc::new(move |method, args| {
            let api = handle
                .api::<A>()
                .ok_or_else(|| format!("NSH component '{id_for_call}' is not mounted"))?;
            crate::nsh_bridge::call_component_method(&*api, method, args)
        })),
    );
    Ok(element.component_ref(&handle))
}

pub(crate) fn component_call(id: &str, method: &str, args: &[Value]) -> Result<Value, String> {
    match mounted(id) {
        Some(MountedRef::Component(call)) => call(method, args),
        Some(MountedRef::Element(_)) => Err(format!("NSH node '{id}' requires componentRef: true")),
        None => Err(format!("NSH component '{id}' is not mounted")),
    }
}
