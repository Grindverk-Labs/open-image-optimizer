//! SSIMULACRA2 for the browser: a few plain functions around fast-ssim2, no
//! generated JavaScript. Pixels are 8-bit RGBA, read as sRGB. Without alpha
//! the fourth byte is ignored.

use fast_ssim2::{PixelFormat, PixelView, Ssimulacra2Config, Ssimulacra2Reference, StripConfig};

fn view(ptr: *const u8, width: usize, height: usize, alpha: bool) -> Option<PixelView<'static>> {
    let bytes = unsafe { std::slice::from_raw_parts(ptr, width * height * 4) };
    let format = if alpha { PixelFormat::RGBA8_SRGB } else { PixelFormat::RGBX8_SRGB };
    PixelView::new(bytes, width as u32, height as u32, width * 4, format).ok()
}

#[unsafe(no_mangle)]
pub extern "C" fn alloc(len: usize) -> *mut u8 {
    Box::into_raw(vec![0u8; len].into_boxed_slice()) as *mut u8
}

/// # Safety
/// `ptr` and `len` must come from one alloc() call.
#[unsafe(no_mangle)]
pub unsafe extern "C" fn dealloc(ptr: *mut u8, len: usize) {
    drop(unsafe { Box::from_raw(std::ptr::slice_from_raw_parts_mut(ptr, len)) });
}

/// Prepares the original. Null when it can't.
#[unsafe(no_mangle)]
pub extern "C" fn reference(ptr: *const u8, width: usize, height: usize, alpha: bool) -> *mut Ssimulacra2Reference {
    view(ptr, width, height, alpha)
        .and_then(|v| Ssimulacra2Reference::new(&v).ok())
        .map_or(std::ptr::null_mut(), |r| Box::into_raw(Box::new(r)))
}

/// # Safety
/// `reference` must come from reference() and not be freed yet.
#[unsafe(no_mangle)]
pub unsafe extern "C" fn reference_free(reference: *mut Ssimulacra2Reference) {
    drop(unsafe { Box::from_raw(reference) });
}

/// Scores an image of the same size against the original: 100 is identical.
/// `strip` rows at a time (less memory), or 0 for all at once. NaN on errors.
///
/// # Safety
/// `reference` must come from reference() and not be freed yet.
#[unsafe(no_mangle)]
pub unsafe extern "C" fn compare(reference: *const Ssimulacra2Reference, ptr: *const u8, alpha: bool, strip: usize) -> f64 {
    let reference = unsafe { &*reference };
    let Some(v) = view(ptr, reference.width(), reference.height(), alpha) else { return f64::NAN };
    let mut config = Ssimulacra2Config::default();
    if strip > 0 {
        config = config.with_strip(StripConfig::new(strip));
    }
    reference.compare_with_config(&v, &config).unwrap_or(f64::NAN)
}
