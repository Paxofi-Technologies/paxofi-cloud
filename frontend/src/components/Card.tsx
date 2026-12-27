import type { HTMLAttributes, ReactNode } from 'react';

export interface CardProps extends HTMLAttributes<HTMLElement> {
  title?: string;
  /** A drawing in a tile before the title. */
  icon?: ReactNode;
  /** One quiet line under the title. */
  subtitle?: ReactNode;
  actions?: ReactNode;
  as?: 'section' | 'article' | 'div';
}

export function Card({ title, icon, subtitle, actions, as: Tag = 'section', className, children, ...rest }: CardProps) {
  return (
    <Tag {...rest} className={['pc-card', className ?? ''].filter(Boolean).join(' ')}>
      {(title || actions) && (
        <header className="pc-card__header">
          {title && (
            <div className="pc-card__heading">
              {icon && (
                <span className="pc-card__icon" aria-hidden="true">
                  {icon}
                </span>
              )}
              <div>
                <h2 className="pc-card__title">{title}</h2>
                {subtitle && <p className="pc-card__subtitle">{subtitle}</p>}
              </div>
            </div>
          )}
          {actions && <div className="pc-card__actions">{actions}</div>}
        </header>
      )}
      {children}
    </Tag>
  );
}
