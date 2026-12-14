function art(kind = "signal") {
  const plane =
    '<path d="M37 70 142 22 103 123 82 88 55 105 60 79Z" fill="#d9ff84"/><path d="M60 79 142 22 82 88 55 105Z" fill="#9cbf54"/><path d="M60 79 142 22 68 84 55 105Z" fill="#fff"/>';
  return (
    '<svg class=art width="175" height="158" viewBox="0 0 175 158"><g fill="none" stroke="#AACAE9" opacity=".48">' +
    [69, 56, 43, 30]
      .map((r) => '<circle cx="92" cy="78" r="' + r + '"/>')
      .join("") +
    '</g><g stroke="#dcff92" stroke-width="2.5" stroke-linecap="round"><path d="M32 35h10m-5-5v10M133 119h10m-5-5v10"/></g>' +
    (kind === "signal"
      ? '<g transform="rotate(12 90 75)"><rect fill="#EDF5FF" x="67" y="31" width="55" height="93" rx="13"/><rect x="71" y="35" width="47" height="85" rx="10" fill="#648DB6"/><path d="M89 40h11M89 115h11" stroke="white" stroke-width="3" stroke-linecap="round"/><path d="M47 66q0-10 10-10h36q10 0 10 10v18q0 10-10 10H67L54 104V94Q47 93 47 84Z" fill="#dfff91"/><path d="m66 75 6 6 13-14" fill="none" stroke="#16283E" stroke-width="4" stroke-linecap="round" stroke-linejoin="round"/></g>'
      : plane) +
    "</svg>"
  );
}
