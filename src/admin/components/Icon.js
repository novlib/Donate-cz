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
};

/**
 * Decorative icon; the text next to it carries the meaning.
 *
 * @param {Object} props      Props.
 * @param {string} props.name Icon name.
 * @return {import('react').ReactElement} SVG.
 */
export default function Icon( { name } ) {
	return (
		<svg
			className="dcz-icon"
			width="14"
			height="14"
			viewBox="0 0 24 24"
			fill="none"
			stroke="currentColor"
			strokeWidth="2.5"
			aria-hidden="true"
			focusable="false"
		>
			{ PATHS[ name ] ?? PATHS.dash }
		</svg>
	);
}
