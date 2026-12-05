/**
 * Small line icons drawn for this plugin (no third-party icon set).
 */

const PATHS = {
	check: <path d="M5 12l5 5 9-10" />,
	clock: (
		<>
			<circle cx="12" cy="12" r="8" />
			<path d="M12 8v4l3 2" />
		</>
	),
	cross: <path d="M6 6l12 12M18 6L6 18" />,
	undo: <path d="M9 14l-4-4 4-4M5 10h10a4 4 0 010 8h-3" />,
	dash: <path d="M6 12h12" />,
	warning: (
		<>
			<path d="M12 4l9 16H3z" />
			<path d="M12 10v4M12 17v.5" />
		</>
	),
	info: (
		<>
			<circle cx="12" cy="12" r="8" />
			<path d="M12 11v5M12 8v.5" />
		</>
	),
	error: (
		<>
			<circle cx="12" cy="12" r="8.5" />
			<path d="M12 8v5M12 16v.5" />
		</>
	),
	heart: (
		<path d="M12 20s-7-4.4-7-10a4 4 0 017-2.6A4 4 0 0119 10c0 5.6-7 10-7 10z" />
	),
	bars: <path d="M4 20V10M10 20V4M16 20v-7M22 20H2" />,
	repeat: (
		<>
			<path d="M4 12a8 8 0 0114-5.3L20 9M20 4v5h-5" />
			<path d="M20 12a8 8 0 01-14 5.3L4 15M4 20v-5h5" />
		</>
	),
	up: <path d="M12 19V5M6 11l6-6 6 6" />,
	down: <path d="M12 5v14M6 13l6 6 6-6" />,
};

/**
 * Decorative icon; the text next to it carries the meaning.
 *
 * @param {Object} props        Props.
 * @param {string} props.name   Icon name.
 * @param {number} [props.size] Size in pixels.
 * @return {import('react').ReactElement} SVG.
 */
export default function Icon( { name, size = 14 } ) {
	return (
		<svg
			className="dcz-icon"
			width={ size }
			height={ size }
			viewBox="0 0 24 24"
			fill="none"
			stroke="currentColor"
			strokeWidth="2.4"
			strokeLinecap="round"
			strokeLinejoin="round"
			aria-hidden="true"
			focusable="false"
		>
			{ PATHS[ name ] ?? PATHS.dash }
		</svg>
	);
}
