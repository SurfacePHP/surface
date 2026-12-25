//! Test host for SurfacePHP's native GPU renderer integration.
#[cfg(target_os = "linux")]
#[path = "../runtime/linux_renderer.rs"]
mod linux_renderer;

#[cfg(target_os = "linux")]
mod linux {
    use nsh_gpu::{wgpu, GpuFrame, GpuRenderer};
    use serde_json::Value;

    #[derive(Default)]
    struct Probe {
        level: f64,
        reported: Option<f64>,
    }

    impl GpuRenderer for Probe {
        fn prepare(&mut self, _: &nsh_gpu::GpuContext<'_>) {
            eprintln!("GPU probe prepared");
        }

        fn set_prop(&mut self, name: &str, value: Option<&Value>) {
            if name == "level" {
                self.level = value.and_then(Value::as_f64).unwrap_or(0.0).clamp(0.0, 1.0);
            }
        }

        fn render(&mut self, frame: &mut GpuFrame<'_>) {
            let target = frame.target().clone();
            {
                let _pass = frame
                    .encoder()
                    .begin_render_pass(&wgpu::RenderPassDescriptor {
                        label: Some("SurfacePHP GPU probe"),
                        color_attachments: &[Some(wgpu::RenderPassColorAttachment {
                            view: &target,
                            depth_slice: None,
                            resolve_target: None,
                            ops: wgpu::Operations {
                                load: wgpu::LoadOp::Clear(wgpu::Color {
                                    r: 1.0 - self.level,
                                    g: self.level,
                                    b: 0.0,
                                    a: 1.0,
                                }),
                                store: wgpu::StoreOp::Store,
                            },
                        })],
                        depth_stencil_attachment: None,
                        timestamp_writes: None,
                        occlusion_query_set: None,
                        multiview_mask: None,
                    });
            }
            if self.reported != Some(self.level) {
                eprintln!("GPU probe drew {}", self.level);
                self.reported = Some(self.level);
                frame.emit("drawn", Value::from(self.level));
            }
        }
    }

    pub fn run() -> std::process::ExitCode {
        nsh_backend::register_gpu_renderer(
            "surface/gpu-probe",
            nsh_gpu::renderer_source(Probe::default),
        );
        surface::desktop_main()
    }
}

#[cfg(target_os = "linux")]
fn main() -> std::process::ExitCode {
    linux_renderer::configure_renderer();
    linux::run()
}

#[cfg(not(target_os = "linux"))]
fn main() {
    eprintln!("This GPU probe requires Linux.");
}
