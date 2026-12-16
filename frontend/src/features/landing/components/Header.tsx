import { useTranslation } from 'react-i18next'
import { Link } from 'react-router-dom'
import { AccountMenu } from '@/features/auth/components/AccountMenu'
import { LanguageSwitcher } from '@/features/shared/components/LanguageSwitcher'
import { Logo } from '@/features/shared/components/Logo'

// Links to the main sections and legal pages.
const SECTIONS = [
  { id: 'who', title: 'targetUsers.title' },
  { id: 'how-it-works', title: 'howItWorks.title' },
  { id: 'faq', title: 'faq.title' },
] as const

export function Header() {
  const { t } = useTranslation()

  return (
    <header className="sticky top-0 z-50 border-b border-tint bg-white/95 backdrop-blur">
      <div className="mx-auto flex h-16 max-w-7xl items-center gap-8 px-4 sm:px-6">
        <Logo />

        <nav
          aria-label={t('nav.label')}
          className="hidden gap-6 text-sm text-muted-foreground lg:flex"
        >
          {SECTIONS.map((section) => (
            <a
              key={section.id}
              href={`/#${section.id}`}
              className="hover:text-ink"
            >
              {t(section.title)}
            </a>
          ))}
          <Link to="/privacy" className="hover:text-ink">
            {t('nav.privacy')}
          </Link>
          <Link to="/terms" className="hover:text-ink">
            {t('legal.terms.title')}
          </Link>
        </nav>
        <div className="ms-auto flex items-center gap-2">
          <AccountMenu />
          <LanguageSwitcher />
        </div>
      </div>
    </header>
  )
}
