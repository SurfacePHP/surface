//! Metadata-driven access to NSH's Rust module functions and constants.
use nsh_core::element::{self as e, ConstantValue, FunctionCall};
use serde_json::{json, Value};
use std::sync::{Arc, OnceLock};

// Upstream registers these modules unconditionally, including their async
// entry points. Filter before both catalog generation and qualified lookup.
fn enabled(name: &str) -> bool {
    match name {
        "Clipboard" => cfg!(feature = "clipboard"),
        "Picker" | "FileDialog" => cfg!(feature = "files"),
        "Haptics" => cfg!(feature = "haptics"),
        "Notifications" => cfg!(feature = "notifications"),
        _ => true,
    }
}

fn specs() -> &'static Vec<(String, Arc<e::ModuleSpec>)> {
    static SPECS: OnceLock<Vec<(String, Arc<e::ModuleSpec>)>> = OnceLock::new();
    SPECS.get_or_init(|| {
        let base = nsh_base::registry();
        let extra = nsh_extra::registry();
        let mut result = Vec::new();
        for registry in base
            .sets()
            .into_iter()
            .chain(extra.sets())
            .chain(nsh_core::runtime::registries())
        {
            let namespace = registry
                .namespace()
                .or_else(|| registry.specifier())
                .unwrap_or("nsh");
            result.extend(
                registry
                    .module_specs()
                    .into_iter()
                    .filter(|spec| enabled(spec.name))
                    .map(|spec| (namespace.to_owned(), spec)),
            );
        }
        result
    })
}

// NSH gives a getter and setter the same property name. PHP module calls
// address members by name only, so expose setters as setMetadata, etc.
fn exported_name(name: &str, setter: bool) -> std::borrow::Cow<'_, str> {
    if !setter {
        return name.into();
    }
    let mut chars = name.chars();
    let first = chars.next().expect("NSH property name").to_ascii_uppercase();
    format!("set{first}{}", chars.as_str()).into()
}

pub fn catalog() -> Value {
    json!(specs()
        .iter()
        .map(|(namespace, spec)| json!({
            "module":namespace,"name":spec.name,
            "functions":spec.functions.iter().map(|function|json!({
                "name":exported_name(function.name, function.setter),"kind":format!("{:?}",function.kind).to_lowercase(),
                "dispatchable":if matches!(function.kind,e::FunctionKind::Op) {
                    crate::SERVICE_NAMES.contains(&format!("{}.{}",spec.name,function.name).as_str())
                } else { true },
                "returns":function.returns,"getter":function.getter,"setter":function.setter,
                "parameters":function.params.iter().map(|(name,kind,optional)|json!({
                    "name":name,"type":kind,"optional":optional
                })).collect::<Vec<_>>()
            })).collect::<Vec<_>>(),
            "constants":spec.constants.iter().map(|constant|constant.name).collect::<Vec<_>>()
        }))
        .collect::<Vec<_>>())
}

pub(crate) async fn invoke(method: &str, args: &[Value]) -> Result<Value, String> {
    let name = args
        .first()
        .and_then(Value::as_str)
        .ok_or("Module name is required")?;
    let member = args
        .get(1)
        .and_then(Value::as_str)
        .ok_or("Module member name is required")?;
    let mut matches = specs().iter().filter(|(namespace, spec)| {
        spec.name == name || format!("{namespace}.{}", spec.name) == name
    });
    let (_, spec) = matches
        .next()
        .ok_or_else(|| format!("Unknown NSH module '{name}'"))?;
    if matches.next().is_some() {
        return Err(format!(
            "Ambiguous NSH module '{name}'; use its qualified name"
        ));
    }
    if method == "Module.constant" {
        let constant = spec
            .constants
            .iter()
            .find(|constant| constant.name == member)
            .ok_or_else(|| format!("Unknown NSH constant '{member}'"))?;
        return Ok(match constant.value {
            ConstantValue::Undefined => Value::Null,
            ConstantValue::String(value) => json!(value),
            ConstantValue::Number(value) => json!(value),
            ConstantValue::Bool(value) => json!(value),
        });
    }
    let function = spec
        .functions
        .iter()
        .find(|function| exported_name(function.name, function.setter) == member)
        .ok_or_else(|| format!("Unknown NSH module function '{member}'"))?;
    let host = crate::nsh_bridge::JsonHost::with_call(&args[2..], None);
    match function.call {
        FunctionCall::Sync(call) => {
            let result = call(&host).map_err(|error| error.to_string())?;
            Ok(host.json_of(result).unwrap_or(Value::Null))
        }
        FunctionCall::Async(call) | FunctionCall::Start(call) => {
            let start = call(&host).map_err(|error| error.to_string())?;
            let result = start().await.map_err(|error| error.to_string())?;
            let result = result
                .to_js_value(&host)
                .map_err(|error| error.to_string())?;
            Ok(host.event_data_json(result))
        }
        FunctionCall::Op(_) => {
            let service = format!("{}.{}", spec.name, member);
            if crate::SERVICE_NAMES.contains(&service.as_str()) {
                Box::pin(crate::services::invoke(&service, &args[2..])).await
            } else {
                Err(format!(
                    "NSH module operation '{service}' requires an explicit native service adapter"
                ))
            }
        }
    }
}
