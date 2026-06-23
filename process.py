#!/usr/bin/env python3
"""
process.py – AI Background Removal & OpenCV Color-based Background Removal
==========================================================================
Usage:
    python process.py --input <path> --detect
    python process.py --input <path> --output <path> [--lasso <json_file>] [--pipeline <photo|logo>]
"""

import argparse
import json
import sys
import os
import traceback

# Tell rembg to look for the model in the Admin user folder where it is already cached
os.environ['U2NET_HOME'] = os.environ.get('U2NET_HOME', r'C:\Users\Admin\.u2net')

import numpy as np
import cv2

# rembg for AI background removal
from rembg import remove, new_session


def load_lasso_points(lasso_file: str) -> list[list[int]] | None:
    """Load lasso selection coordinates from a JSON file."""
    if not lasso_file or not os.path.isfile(lasso_file):
        return None

    try:
        with open(lasso_file, 'r') as f:
            data = json.load(f)

        # Expect a list of {x, y} objects or [[x,y], ...]
        points = []
        for pt in data:
            if isinstance(pt, dict):
                points.append([int(pt['x']), int(pt['y'])])
            elif isinstance(pt, (list, tuple)) and len(pt) >= 2:
                points.append([int(pt[0]), int(pt[1])])

        return points if len(points) >= 3 else None
    except Exception as e:
        print(f"Warning: Could not parse lasso file: {e}", file=sys.stderr)
        return None


def create_lasso_mask(shape: tuple, points: list[list[int]]) -> np.ndarray:
    """
    Create a binary mask from lasso polygon points.
    White (255) = inside selection, Black (0) = outside.
    """
    mask = np.zeros(shape[:2], dtype=np.uint8)
    pts = np.array(points, dtype=np.int32).reshape((-1, 1, 2))
    cv2.fillPoly(mask, [pts], 255)
    return mask


def refine_mask_with_grabcut(image: np.ndarray, lasso_mask: np.ndarray) -> np.ndarray:
    """
    Use GrabCut with the lasso mask as initialization to refine edges.
    Returns a refined binary mask.
    """
    # Convert lasso mask to GrabCut format
    gc_mask = np.where(lasso_mask == 255, cv2.GC_PR_FGD, cv2.GC_PR_BGD).astype(np.uint8)

    # Erode the lasso mask to find definite foreground
    kernel = cv2.getStructuringElement(cv2.MORPH_ELLIPSE, (15, 15))
    fg_mask = cv2.erode(lasso_mask, kernel, iterations=2)
    gc_mask[fg_mask == 255] = cv2.GC_FGD

    # Dilate the lasso mask to find definite background outside
    bg_mask = cv2.dilate(lasso_mask, kernel, iterations=3)
    gc_mask[bg_mask == 0] = cv2.GC_BGD

    # Run GrabCut
    bgd_model = np.zeros((1, 65), np.float64)
    fgd_model = np.zeros((1, 65), np.float64)

    try:
        cv2.grabCut(image, gc_mask, None, bgd_model, fgd_model, 5, cv2.GC_INIT_WITH_MASK)
    except cv2.error:
        # Fallback: just use the lasso mask as-is
        return lasso_mask

    # Extract foreground mask
    result_mask = np.where(
        (gc_mask == cv2.GC_FGD) | (gc_mask == cv2.GC_PR_FGD), 255, 0
    ).astype(np.uint8)

    return result_mask


def detect_image_type(input_path: str) -> dict:
    """
    Analyze image to classify it as 'photo' or 'logo'.
    Returns a dict with 'type' and 'confidence'.
    """
    image = cv2.imread(input_path)
    if image is None:
        raise ValueError(f"Cannot read image: {input_path}")

    h, w = image.shape[:2]

    # Resize for fast processing and noise reduction
    max_size = 200
    scale = min(max_size / w, max_size / h)
    if scale < 1.0:
        resized = cv2.resize(image, (int(w * scale), int(h * scale)), interpolation=cv2.INTER_AREA)
    else:
        resized = image.copy()

    rh, rw = resized.shape[:2]
    total_pixels = rh * rw

    # Convert to grayscale
    gray = cv2.cvtColor(resized, cv2.COLOR_BGR2GRAY)

    # Color quantization (simplify color space to count distinct color regions)
    quantized = (resized // 32) * 32
    pixels = quantized.reshape(-1, 3)
    unique_colors, counts = np.unique(pixels, axis=0, return_counts=True)
    num_unique = len(unique_colors)

    # Dominant colors distribution
    sorted_counts = sorted(counts, reverse=True)
    top2_ratio = sum(sorted_counts[:2]) / total_pixels if len(sorted_counts) >= 2 else 1.0
    top3_ratio = sum(sorted_counts[:3]) / total_pixels if len(sorted_counts) >= 3 else 1.0

    # Border uniformity
    top_border = resized[0, :, :]
    bottom_border = resized[-1, :, :]
    left_border = resized[:, 0, :]
    right_border = resized[:, -1, :]
    border_pixels = np.concatenate([top_border, bottom_border, left_border, right_border], axis=0)
    border_gray = cv2.cvtColor(border_pixels.reshape(-1, 1, 3), cv2.COLOR_BGR2GRAY).flatten()

    border_std = np.std(border_gray)
    median_border_color = np.median(border_gray)
    pct_close_to_median = np.sum(np.abs(border_gray - median_border_color) < 15) / len(border_gray)

    border_is_solid = border_std < 10.0 or pct_close_to_median > 0.85
    border_is_white = median_border_color > 240 and border_is_solid

    # Edge Sharpness and Gradient Distribution
    sobelx = cv2.Sobel(gray, cv2.CV_64F, 1, 0, ksize=3)
    sobely = cv2.Sobel(gray, cv2.CV_64F, 0, 1, ksize=3)
    grad_mag = np.sqrt(sobelx**2 + sobely**2)

    flat_pixels = np.sum(grad_mag < 10)
    edge_pixels = np.sum(grad_mag > 50)
    mid_pixels = total_pixels - flat_pixels - edge_pixels
    mid_gradient_ratio = mid_pixels / total_pixels

    # Scoring: Higher score = more logo-like, lower score = more photo-like
    score = 50.0

    if num_unique <= 8:
        score += 25
    elif num_unique <= 16:
        score += 15
    elif num_unique <= 32:
        score += 5
    elif num_unique > 100:
        score -= 25
    elif num_unique > 64:
        score -= 15

    if top2_ratio > 0.8:
        score += 20
    elif top2_ratio > 0.6:
        score += 10
    elif top2_ratio < 0.3:
        score -= 20

    if border_is_solid:
        score += 20
        if border_is_white:
            score += 10
    else:
        score -= 15

    if mid_gradient_ratio > 0.4:
        score -= 20
    elif mid_gradient_ratio < 0.15:
        score += 15

    score = max(0.0, min(100.0, score))

    if score >= 50.0:
        img_type = "logo"
        confidence = int(score)
    else:
        img_type = "photo"
        confidence = int(100 - score)

    confidence = max(50, min(100, confidence))

    return {
        "type": img_type,
        "confidence": confidence
    }


def process_photo(input_path: str, output_path: str, lasso_file: str = None) -> dict:
    """
    AI-based background removal using rembg (U2-Net).
    """
    image = cv2.imread(input_path, cv2.IMREAD_UNCHANGED)
    if image is None:
        raise ValueError(f"Cannot read image: {input_path}")

    h, w = image.shape[:2]

    # Convert to RGB for rembg
    if image.shape[2] == 4:
        image_rgb = cv2.cvtColor(image, cv2.COLOR_BGRA2BGR)
    else:
        image_rgb = image.copy()

    # Read image bytes for rembg
    _, img_encoded = cv2.imencode('.png', image_rgb)
    img_bytes = img_encoded.tobytes()

    # AI Background Removal with rembg
    session = new_session("u2net")
    result_bytes = remove(
        img_bytes,
        session=session,
        alpha_matting=False
    )

    # Decode the result
    result_array = np.frombuffer(result_bytes, np.uint8)
    result_image = cv2.imdecode(result_array, cv2.IMREAD_UNCHANGED)

    if result_image is None:
        raise ValueError("rembg produced invalid output")

    # Apply Lasso Mask if provided
    lasso_points = load_lasso_points(lasso_file)

    if lasso_points is not None:
        lasso_mask = create_lasso_mask((h, w), lasso_points)
        refined_lasso = refine_mask_with_grabcut(image_rgb, lasso_mask)

        ai_alpha = result_image[:, :, 3].astype(np.float32) / 255.0
        lasso_alpha = refined_lasso.astype(np.float32) / 255.0

        # Smooth lasso mask edges
        lasso_alpha = cv2.GaussianBlur(lasso_alpha, (7, 7), 0)
        combined_alpha = (ai_alpha * lasso_alpha * 255).astype(np.uint8)

        kernel = np.ones((2, 2), np.uint8)
        combined_alpha = cv2.erode(combined_alpha, kernel, iterations=1)
        result_image[:, :, 3] = combined_alpha

    # Save Output
    os.makedirs(os.path.dirname(output_path) if os.path.dirname(output_path) else '.', exist_ok=True)
    cv2.imwrite(output_path, result_image, [cv2.IMWRITE_PNG_COMPRESSION, 6])

    return {
        "success": True,
        "output": output_path,
        "original_width": w,
        "original_height": h,
        "width": w,
        "height": h,
        "crop_box": [0, 0, w, h],
    }


def process_logo(input_path: str, output_path: str, lasso_file: str = None) -> dict:
    """
    OpenCV flood-fill and connected components based background removal for logos/graphics.
    """
    image = cv2.imread(input_path, cv2.IMREAD_UNCHANGED)
    if image is None:
        raise ValueError(f"Cannot read image: {input_path}")

    h, w = image.shape[:2]

    # Discard alpha if present for color analysis, but keep track of it
    if image.shape[2] == 4:
        img_bgr = cv2.cvtColor(image, cv2.COLOR_BGRA2BGR)
        orig_alpha = image[:, :, 3]
    else:
        img_bgr = image.copy()
        orig_alpha = None

    # Detect background color using the median of border pixels
    top_border = img_bgr[0, :, :]
    bottom_border = img_bgr[-1, :, :]
    left_border = img_bgr[:, 0, :]
    right_border = img_bgr[:, -1, :]
    border_pixels = np.concatenate([top_border, bottom_border, left_border, right_border], axis=0)
    bg_color = np.median(border_pixels, axis=0).astype(np.uint8)

    # 1. Generate a continuous difference map from the background color
    diff = cv2.absdiff(img_bgr, bg_color)
    diff_max = np.max(diff, axis=2)

    # Smooth the difference map with a Gaussian filter to filter out high-frequency noise and pixelation
    diff_smoothed = cv2.GaussianBlur(diff_max.astype(np.float32), (3, 3), 0)

    # Threshold to create a smooth binary background mask
    # Values close to background (diff < 25) are background candidates
    bg_mask = (diff_smoothed < 25).astype(np.uint8) * 255

    # 2. Analyze connected background components to remove internal letter holes (b, o, d)
    # while preserving very thin details/lines (like paper plane fold lines)
    num_labels, labels, stats, centroids = cv2.connectedComponentsWithStats(bg_mask, connectivity=8)
    
    final_bg_mask = np.zeros((h, w), dtype=np.uint8)
    
    for i in range(1, num_labels):
        area = stats[i, cv2.CC_STAT_AREA]
        left = stats[i, cv2.CC_STAT_LEFT]
        top = stats[i, cv2.CC_STAT_TOP]
        width = stats[i, cv2.CC_STAT_WIDTH]
        height = stats[i, cv2.CC_STAT_HEIGHT]
        
        # Check if the component touches the image borders
        touches_border = (left <= 1) or (top <= 1) or (left + width >= w - 1) or (top + height >= h - 1)
        
        # If it touches the border, it is part of the outer background.
        # If it is inside the logo, only remove it if it represents a substantial hole (area > 30)
        # and is not a thin line/stroke (min dimension > 2 pixels)
        is_hole = (not touches_border) and (area > 30) and (min(width, height) > 2)
        
        if touches_border or is_hole:
            final_bg_mask[labels == i] = 255

    # 3. Defringe / Anti-halo edge color cleanup
    # We identify the boundary of the background mask where colors are blended with background
    dilated_bg = cv2.dilate(final_bg_mask, np.ones((3, 3), dtype=np.uint8), iterations=2)
    fringe_mask = cv2.subtract(dilated_bg, final_bg_mask)
    
    # Inpaint the BGR image in the fringe mask region to propagate logo colors to edges
    img_bgr_clean = cv2.inpaint(img_bgr, fringe_mask, 3, cv2.INPAINT_TELEA)

    # 4. Construct binary alpha channel (Background = 0, Logo = 255)
    alpha = np.where(final_bg_mask == 255, 0, 255).astype(np.uint8)

    # If the original image had an alpha channel, preserve existing transparency
    if orig_alpha is not None:
        alpha = cv2.bitwise_and(alpha, orig_alpha)

    # Apply Lasso mask if provided (limits background removal to inside lasso region, sets outside to transparent)
    lasso_points = load_lasso_points(lasso_file)
    if lasso_points is not None:
        lasso_mask = create_lasso_mask((h, w), lasso_points)
        alpha = np.where(lasso_mask == 255, alpha, 0).astype(np.uint8)

    # Build transparent PNG using the defringed BGR image and binary alpha
    result_image = np.zeros((h, w, 4), dtype=np.uint8)
    result_image[:, :, 0:3] = img_bgr_clean
    result_image[:, :, 3] = alpha

    # 5. Autocrop output to the bounding box of the remaining visible logo pixels
    w_orig, h_orig = w, h
    crop_box = [0, 0, w, h]
    non_zero = cv2.findNonZero(alpha)
    if non_zero is not None:
        x_box, y_box, w_box, h_box = cv2.boundingRect(non_zero)
        result_image = result_image[y_box:y_box+h_box, x_box:x_box+w_box]
        w, h = w_box, h_box
        crop_box = [int(x_box), int(y_box), int(w_box), int(h_box)]

    # Save Output
    os.makedirs(os.path.dirname(output_path) if os.path.dirname(output_path) else '.', exist_ok=True)
    cv2.imwrite(output_path, result_image, [cv2.IMWRITE_PNG_COMPRESSION, 6])

    return {
        "success": True,
        "output": output_path,
        "original_width": w_orig,
        "original_height": h_orig,
        "width": w,
        "height": h,
        "crop_box": crop_box,
    }


def main():
    parser = argparse.ArgumentParser(description="Image Processing Service")
    parser.add_argument('--input', required=True, help="Input image path")
    parser.add_argument('--output', default=None, help="Output image path (not required for --detect)")
    parser.add_argument('--lasso', default=None, help="Lasso coordinates JSON file")
    parser.add_argument('--detect', action='store_true', help="Only run image type detection")
    parser.add_argument('--pipeline', choices=['photo', 'logo'], default='photo', help="Processing pipeline to run")
    args = parser.parse_args()

    try:
        if args.detect:
            result = detect_image_type(args.input)
            print(json.dumps(result))
            sys.exit(0)

        if not args.output:
            raise ValueError("--output is required when not running in --detect mode")

        if args.pipeline == 'logo':
            result = process_logo(args.input, args.output, args.lasso)
        else:
            result = process_photo(args.input, args.output, args.lasso)

        print(json.dumps(result))

    except Exception as e:
        traceback.print_exc()
        error_response = {"success": False, "error": str(e)}
        print(json.dumps(error_response))
        sys.exit(1)


if __name__ == '__main__':
    main()
