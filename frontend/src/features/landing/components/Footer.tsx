import { useTranslation } from 'react-i18next'

export function Footer() {
  const { t } = useTranslation()
  const currentYear = new Date().getFullYear()

  return (
    <footer className="border-t border-tint bg-white py-8 text-sm text-muted-foreground">
      <div className="mx-auto max-w-6xl space-y-6 px-5">
        <nav
          aria-label={t('footer.navigationLabel')}
          className="flex flex-wrap items-center justify-center gap-x-6 gap-y-3"
        >
          <a href="/" className="transition-colors hover:text-ink">
            {t('footer.home')}
          </a>

          <a href="/#faq" className="transition-colors hover:text-ink">
            {t('footer.faq')}
          </a>

          <a href="/privacy" className="transition-colors hover:text-ink">
            {t('footer.privacy')}
          </a>

          <a href="/terms" className="transition-colors hover:text-ink">
            {t('footer.terms')}
          </a>

          <span className="cursor-default">
            {t('footer.contact')}
          </span>
        </nav>

        <div className="space-y-2 text-center">
          {/* The disclaimer wording is from the MVP Definition, section 9. */}
          <p>{t('disclaimer')}</p>

          <p dir="auto">
            © {currentYear} {t('footer.copyright')}
          </p>

          <p>{t('footer.studio')}</p>
        </div>
      </div>
    </footer>
  )
}