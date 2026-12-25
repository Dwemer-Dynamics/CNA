import type { ComponentChildren } from 'preact';

/** Bold, italic, code and links; anything else stays as text. */
function inline(text: string): ComponentChildren[] {
  const out: ComponentChildren[] = [];
  const pattern = /`([^`]+)`|\*\*(.+?)\*\*|(?<![\w*])[*_]([^*_]+)[*_](?![\w*])|\[([^\]]+)\]\([^)]*\)/g;
  let from = 0;
  for (const match of text.matchAll(pattern)) {
    out.push(text.slice(from, match.index));
    const [whole, code, bold, italic, link] = match;
    if (code) out.push(<code>{code}</code>);
    else if (bold) out.push(<strong>{inline(bold)}</strong>);
    else if (italic) out.push(<em>{italic}</em>);
    else out.push(link);
    from = match.index + whole.length;
  }
  out.push(text.slice(from));
  return out;
}

const cells = (row: string) => row.replace(/^\s*\||\|\s*$/g, '').split('|').map((cell) => cell.trim());

/** Renders the Markdown subset used by the rules files. Text never becomes HTML. */
export function Markdown({ source }: { source: string }) {
  const lines = source.replace(/^---\r?\n[\s\S]*?\r?\n---\r?\n/, '').split(/\r?\n/).filter((line) => !/^\s*(:::|<!--)/.test(line));
  const out: ComponentChildren[] = [];
  for (let i = 0; i < lines.length; ) {
    const line = lines[i]!;
    const take = (test: RegExp) => {
      const from = i;
      while (i < lines.length && test.test(lines[i]!)) i++;
      return lines.slice(from, i);
    };
    if (!line.trim()) {
      i++;
    } else if (/^#{1,6}\s/.test(line)) {
      out.push(<h4>{inline(line.replace(/^#+\s*/, ''))}</h4>);
      i++;
    } else if (/^\s*\|/.test(line)) {
      const [head, ...rows] = take(/^\s*\|/).filter((row) => !/^[\s|:-]+$/.test(row));
      out.push(
        <div class="md-table">
          <table>
            {head && <thead><tr>{cells(head).map((c) => <th>{inline(c)}</th>)}</tr></thead>}
            <tbody>{rows.map((row) => <tr>{cells(row).map((c) => <td>{inline(c)}</td>)}</tr>)}</tbody>
          </table>
        </div>,
      );
    } else if (/^\s*[-*]\s/.test(line)) {
      out.push(<ul>{take(/^\s*[-*]\s/).map((item) => <li>{inline(item.replace(/^\s*[-*]\s+/, ''))}</li>)}</ul>);
    } else if (/^\s*\d+\.\s/.test(line)) {
      out.push(<ol>{take(/^\s*\d+\.\s/).map((item) => <li>{inline(item.replace(/^\s*\d+\.\s+/, ''))}</li>)}</ol>);
    } else {
      const from = i++;
      while (i < lines.length && lines[i]!.trim() && !/^(#|\s*\||\s*[-*]\s|\s*\d+\.\s)/.test(lines[i]!)) i++;
      out.push(<p>{inline(lines.slice(from, i).join(' ').replace(/^>\s*/, ''))}</p>);
    }
  }
  return <div class="md">{out}</div>;
}
